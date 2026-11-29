<?php

declare(strict_types=1);

namespace VetBoard;

/**
 * A short pause on calls to PMS after it has refused us or stopped answering.
 *
 * Public pages (registration, points lookup) call PMS while a person waits. When PMS is down or
 * refuses our key, every one of those calls would otherwise hold a web worker for several seconds,
 * and a busy day fills every worker. While the pause is on, those calls return "unavailable" at once
 * and the pages carry on without PMS. The state is one small file, shared by all workers in the container.
 */
final class PmsBreaker
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? rtrim(sys_get_temp_dir(), '/') . '/cpd_pms_breaker';
    }

    public function isOpen(?int $now = null): bool
    {
        if (!is_file($this->file)) {
            return false;
        }

        $until = (int) trim((string) file_get_contents($this->file));

        return $until > ($now ?? time());
    }

    public function trip(int $seconds, ?int $now = null): void
    {
        file_put_contents($this->file, (string) (($now ?? time()) + max(1, $seconds)), LOCK_EX);
    }

    public function reset(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }
}
