<?php
declare(strict_types=1);
namespace TosunDebug\SaasPreflight;

interface TenantAdapter
{
    /** Switch tenant using the application's normal bootstrapping path. */
    public function activate(string $tenant): void;
    /** Return only the scalar values explicitly requested by the caller. */
    public function inspect(array $keys): array;
}
