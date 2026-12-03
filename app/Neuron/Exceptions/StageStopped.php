<?php

namespace App\Neuron\Exceptions;

use Throwable;

/** Un motivo que detiene la etapa sin reintentos: reintentar daría lo mismo. Su mensaje es para el usuario. */
interface StageStopped extends Throwable {}
