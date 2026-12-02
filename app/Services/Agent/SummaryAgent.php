<?php

namespace App\Services\Agent;

use App\Models\AgentMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\MessageDeserializer;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\ToolResultMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Tools\ToolCall;
use UnexpectedValueException;

/**
 * Agente de apoyo: resume los mensajes que la ventana de contexto ya dejó fuera (archivados). Usa las
 * claves del dueño de la conversación, no tiene herramientas y solo escribe el resumen.
 *
 * Avanza por partes: cada una suma mensajes al resumen anterior y se guarda, así un reintento sigue
 * desde la última.
 */
final readonly class SummaryAgent
{
    public function __construct(
        private AiProviders $providers,
        private string $instructions,
        private int $inputChars,
        private int $messageChars,
        private int $summaryChars,
        private int $timeout,
    ) {}

    /** Si hay mensajes archivados que el resumen todavía no cubre. */
    public static function isBehind(Conversation $conversation): bool
    {
        return self::pending($conversation, self::lastCovered($conversation))->exists();
    }

    /**
     * Resume la parte siguiente.
     *
     * @return bool si avanzó: con false no queda nada que resumir
     *
     * @throws MissingAiKey
     */
    public function advance(Conversation $conversation): bool
    {
        $summary = ConversationSummary::query()->where('conversacion_id', $conversation->getKey())->first();
        $covered = $summary->ultimo_mensaje_id ?? 0;
        [$transcript, $last] = $this->transcript($conversation, $covered);
        if ($last === null) {
            return false;
        }
        $this->save($conversation, $covered, $last, $transcript === '' ? ($summary->contenido ?? '') : $this->summarize($conversation, $summary?->contenido, $transcript));

        return true;
    }

    private function summarize(Conversation $conversation, ?string $previous, string $transcript): string
    {
        $answer = Agent::make()
            // Un hilo propio de esta llamada: nada se guarda en la conversación.
            ->setThreadId((string) Str::ulid())
            ->setAiProvider($this->providers->for($conversation->user_id, timeout: $this->timeout))
            ->setInstructions($this->instructions)
            ->chat(new UserMessage(json_encode(
                ['resumen_anterior' => $previous, 'mensajes' => $transcript],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            )))
            ->getMessage();
        $text = ThinkingTags::strip((string) $answer?->getContent());
        if ($text === '') {
            throw new UnexpectedValueException('El modelo no devolvió ningún resumen.');
        }

        return Str::limit($text, $this->summaryChars);
    }

    /** Solo si nadie avanzó mientras tanto y la conversación sigue existiendo. */
    private function save(Conversation $conversation, int $covered, int $last, string $content): void
    {
        DB::transaction(function () use ($conversation, $covered, $last, $content) {
            $exists = Conversation::query()->whereKey($conversation->getKey())->lockForUpdate()->exists();
            if ($exists && self::lastCovered($conversation) === $covered) {
                ConversationSummary::query()->updateOrCreate(
                    ['conversacion_id' => $conversation->getKey()],
                    ['contenido' => $content, 'ultimo_mensaje_id' => $last],
                );
            }
        });
    }

    /** @return array{string, ?int} los mensajes que caben en una parte y el id del último */
    private function transcript(Conversation $conversation, int $covered): array
    {
        $lines = [];
        $last = null;
        $length = 0;
        foreach (self::pending($conversation, $covered)->lazyById(100) as $row) {
            $line = $this->line(self::message($row));
            $length += Str::length($line);
            if ($lines !== [] && $length > $this->inputChars) {
                break;
            }
            $last = $row->id;
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return [implode("\n\n", $lines), $last];
    }

    private function line(Message $message): string
    {
        $text = trim((string) $message->getContent());
        $calls = match (true) {
            $message instanceof ToolResultMessage => collect($message->getToolCalls())->map(fn (ToolCall $call) => "[resultado de {$call->getName()}] ".$call->getResult()),
            $message instanceof ToolCallMessage => collect($message->getToolCalls())->map(fn (ToolCall $call) => "[pide {$call->getName()}] ".json_encode($call->getInputs(), JSON_UNESCAPED_UNICODE)),
            default => new Collection,
        };
        $body = $calls->prepend($text)->filter()->implode("\n");
        $author = $message instanceof UserMessage && ! $message instanceof ToolResultMessage ? 'Usuario' : 'Agente';

        return $body === '' ? '' : "{$author}: ".Str::limit($body, $this->messageChars);
    }

    private static function message(AgentMessage $row): Message
    {
        // Como lo arma EloquentMessageStore.
        return (new MessageDeserializer)->deserialize([...($row->meta ?? []), 'role' => $row->role, 'content' => $row->content, '__id' => $row->message_id]);
    }

    private static function lastCovered(Conversation $conversation): int
    {
        return (int) ConversationSummary::query()->where('conversacion_id', $conversation->getKey())->value('ultimo_mensaje_id');
    }

    /** @return Builder<AgentMessage> */
    private static function pending(Conversation $conversation, int $covered): Builder
    {
        return AgentMessage::query()->where('thread_id', $conversation->getKey())->whereNotNull('archived_at')->where('id', '>', $covered);
    }
}
