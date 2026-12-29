<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

/** A process-local nonce distinguishes worker restarts with a reused PID. */
final class WorkerIdentity
{
    private static ?string $id = null;
    public static function id(): string { return self::$id ??= bin2hex(random_bytes(16)); }
}
