<?php

namespace Awove\Core\Imports;

/** Process-private, read-only plaintext view. Never creates or casts to an OS plaintext file. */
final class EncryptedIntakeStream
{
    public mixed $context;

    private ?EncryptedIntake $owner = null;

    private int $position = 0;

    private int $frameIndex = -1;

    private ?\SensitiveParameterValue $frame = null;

    private int $size = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        if (! in_array($mode, ['r', 'rb'], true) || ! ($owner = EncryptedIntake::resolve($path))) {
            return false;
        }
        $owner->authenticate();
        $owner->attach($this);
        $this->owner = $owner;
        $this->size = $owner->stat()['size'];

        return true;
    }

    public function stream_read(int $count): string
    {
        $this->requireOpen();
        $size = $this->owner->stat()['size'];
        if ($this->position >= $size) {
            return '';
        }
        $index = intdiv($this->position, 65536);
        if ($index !== $this->frameIndex) {
            $this->wipe();
            $this->frame = new \SensitiveParameterValue($this->owner->frame($index));
            $this->frameIndex = $index;
        }
        $offset = $this->position % 65536;
        $this->requireOpen();
        $frame = $this->frame?->getValue();
        if (! is_string($frame)) {
            throw new \RuntimeException('Encrypted import intake is unavailable.');
        }
        $out = substr($frame, $offset, min($count, strlen($frame) - $offset));
        $this->requireOpen();
        $this->position += strlen($out);

        return $out;
    }

    public function stream_eof(): bool
    {
        return $this->owner === null || $this->position >= $this->size;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $this->requireOpen();
        $at = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->owner->stat()['size'] + $offset,
            default => -1,
        };
        if ($at < 0 || $at > EncryptedIntake::MAX_BYTES) {
            return false;
        }
        $this->position = $at;

        return true;
    }

    public function stream_stat(): array
    {
        $this->requireOpen();

        return $this->owner->stat();
    }

    public function url_stat(string $path, int $flags): array|false
    {
        try {
            return EncryptedIntake::resolve($path)?->stat() ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    public function stream_close(): void
    {
        $this->owner?->detach($this);
        $this->invalidate();
    }

    /** @internal Exact instance identity, never a URI/path substring match. */
    public function belongsTo(EncryptedIntake $owner): bool
    {
        return $this->owner === $owner;
    }

    /** @internal Revoked even if a caller retained an already-open resource. */
    public function invalidate(): void
    {
        $this->wipe();
        $this->owner = null;
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return false;
    }

    public function stream_cast(int $castAs): bool
    {
        throw new \RuntimeException('Encrypted import intake cannot expose a file descriptor.');
    }

    public function __debugInfo(): array
    {
        return ['position' => $this->position];
    }

    public function __serialize(): array
    {
        throw new \RuntimeException('Encrypted import intake is not serializable.');
    }

    public function __unserialize(array $data): void
    {
        throw new \RuntimeException('Encrypted import intake is not serializable.');
    }

    private function __clone() {}

    private function wipe(): void
    {
        $frame = $this->frame?->getValue();
        $this->frame = null;
        if (is_string($frame) && $frame !== '') {
            sodium_memzero($frame);
        }
        $this->frameIndex = -1;
    }

    private function requireOpen(): void
    {
        if (! $this->owner?->isOpen()) {
            throw new \RuntimeException('Encrypted import intake is unavailable.');
        }
    }
}
