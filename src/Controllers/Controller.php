<?php
declare(strict_types=1);

namespace OpenGraph\Controllers;

use OpenGraph\Core\Database;
use OpenGraph\Core\HttpException;
use OpenGraph\Core\Request;
use OpenGraph\Security\Crypto;

abstract class Controller
{
    protected function db(): Database
    {
        return Database::get();
    }

    protected function crypto(): Crypto
    {
        return Crypto::fromEnv();
    }

    protected function str(Request $r, string $key, int $max = 255, bool $required = true, string $label = ''): string
    {
        $v = $r->input($key);
        $v = is_scalar($v) ? trim((string) $v) : '';
        if ($required && $v === '') {
            throw new HttpException(422, 'Campo obrigatório: ' . ($label ?: $key) . '.', ['field' => $key]);
        }
        if (mb_strlen($v) > $max) {
            throw new HttpException(422, 'Campo muito longo: ' . ($label ?: $key) . '.', ['field' => $key]);
        }
        return $v;
    }

    protected function int(Request $r, string $key, ?int $default = null, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        $v = $r->input($key, $default);
        if ($v === null || $v === '' || !is_numeric($v)) {
            if ($default !== null) {
                return $default;
            }
            throw new HttpException(422, "Campo numérico obrigatório: $key.", ['field' => $key]);
        }
        $i = (int) $v;
        if ($i < $min || $i > $max) {
            throw new HttpException(422, "Valor fora do intervalo para $key ($min–$max).", ['field' => $key]);
        }
        return $i;
    }

    protected function bool(Request $r, string $key, bool $default = false): bool
    {
        $v = $r->input($key);
        if ($v === null) {
            return $default;
        }
        return filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    protected function email(Request $r, string $key = 'email'): string
    {
        $v = strtolower($this->str($r, $key, 254, true, 'e-mail'));
        if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'E-mail inválido.', ['field' => $key]);
        }
        return $v;
    }

    /** @return list<int> */
    protected function intList(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        return array_values(array_unique(array_map('intval', array_filter($v, fn ($x) => is_numeric($x)))));
    }

    protected static function jsonCol(mixed $v): mixed
    {
        return is_string($v) ? json_decode($v, true) : $v;
    }
}
