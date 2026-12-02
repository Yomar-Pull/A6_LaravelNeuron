-- Corre solo la primera vez que se crea el volumen de PostgreSQL.
-- Base aparte para los tests, así nunca borran la base central.
CREATE DATABASE testing OWNER laravel;
