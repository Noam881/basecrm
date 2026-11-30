<?php

namespace Awove\Core\Imports;

use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use WeakReference;

/**
 * One import's temporary ciphertext. Its random key exists only in this process.
 * Native final storage/receipts are unchanged; an interrupted scratch file is not a recoverable upload.
 */
final class EncryptedIntake
{
    public const MAX_BYTES = 104857600;

    private const CHUNK = 65536;

    private const MAGIC = 'CRMINTK1';

    private const SCHEME = 'crmimport';

    /** @var array<string, WeakReference<self>> */
    private static array $registry = [];

    private static bool $registered = false;

    /** @var resource|null */
    private $handle = null;

    private ?SensitiveParameterValue $key = null;

    private ?string $prefix = null;

    private string $path;

    private SensitiveParameterValue $capability;

    private SensitiveParameterValue $filename;

    private array $identity = [];

    private bool $closed = true;

    /** @var \WeakMap<EncryptedIntakeStream, bool> */
    private \WeakMap $readers;

    private function __construct(private int $size, #[SensitiveParameter] string $filename)
    {
        $this->readers = new \WeakMap;
        $this->filename = new SensitiveParameterValue($filename);
        $this->capability = new SensitiveParameterValue(bin2hex(random_bytes(24)));
        $this->key = new SensitiveParameterValue(random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
        $this->prefix = random_bytes(16);
        $this->closed = false;
    }

    public static function fromBytes(#[SensitiveParameter] string $bytes, #[SensitiveParameter] string $filename, ?string $privateDirectory = null): self
    {
        self::require(extension_loaded('sodium') && extension_loaded('fileinfo') && function_exists('posix_geteuid')
            && strlen($bytes) > 0 && strlen($bytes) <= self::MAX_BYTES
            && $filename !== '' && strlen($filename) <= 4096 && mb_check_encoding($filename, 'UTF-8') && ! str_contains($filename, "\0"));
        $directory = self::directory($privateDirectory ?? self::defaultDirectory());
        self::register();
        $intake = new self(strlen($bytes), $filename);
        try {
            $intake->path = $directory.'/'.bin2hex(random_bytes(24)).'.enc';
            $mask = umask(0077);
            try {
                $intake->handle = fopen($intake->path, 'x+b');
            } finally {
                umask($mask);
            }
            self::require(is_resource($intake->handle) && chmod($intake->path, 0600));
            $intake->identity = fstat($intake->handle);
            self::require(is_array($intake->identity));
            $intake->write(self::MAGIC.$intake->prefix);
            for ($index = 0, $offset = 0; $offset < $intake->size; $index++, $offset += self::CHUNK) {
                $plain = substr($bytes, $offset, self::CHUNK);
                try {
                    $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $intake->aad($index), $intake->nonce($index), self::secret($intake->key));
                    $intake->write($cipher);
                } finally {
                    sodium_memzero($plain);
                }
            }
            self::require(fflush($intake->handle) && fsync($intake->handle));
            $intake->authenticate();
            self::$registry[self::secret($intake->capability)] = WeakReference::create($intake);

            return $intake;
        } catch (\Throwable) {
            $intake->close();
            throw new HttpException(503, 'Encrypted import intake is unavailable.');
        }
    }

    public function file(): EncryptedUploadedFile
    {
        $this->assertSealed();

        return new EncryptedUploadedFile($this, self::secret($this->filename));
    }

    /** @internal Opaque process-local capability, never a filesystem or provider URL. */
    public function uri(): string
    {
        self::require($this->isOpen());

        return self::SCHEME.'://'.self::secret($this->capability);
    }

    public function isOpen(): bool
    {
        return ! $this->closed && is_resource($this->handle) && $this->key instanceof SensitiveParameterValue;
    }

    /** @internal Only the wrapper resolves a capability; it does not accept file paths. */
    public static function resolve(string $uri): ?self
    {
        if (! preg_match('~^'.self::SCHEME.'://([a-f0-9]{48})$~D', $uri, $match)) {
            return null;
        }
        $owner = (self::$registry[$match[1]] ?? null)?->get();

        return $owner?->isOpen() ? $owner : null;
    }

    /** Authenticate the complete sealed object before a stream can release its first byte. */
    public function authenticate(): void
    {
        $this->assertSealed();
        self::require(fseek($this->handle, 0) === 0 && $this->readExact(strlen(self::MAGIC) + 16) === self::MAGIC.$this->prefix);
        for ($index = 0; $index < $this->chunks(); $index++) {
            $plain = $this->frame($index);
            sodium_memzero($plain);
        }
    }

    /** @internal Decryption is bounded to one independently authenticated frame. */
    public function frame(int $index): string
    {
        $this->assertSealed();
        self::require($index >= 0 && $index < $this->chunks());
        $length = min(self::CHUNK, $this->size - $index * self::CHUNK) + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        $offset = strlen(self::MAGIC) + 16 + $index * (self::CHUNK + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES);
        self::require(fseek($this->handle, $offset) === 0);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($this->readExact($length), $this->aad($index), $this->nonce($index), self::secret($this->key));
        self::require($this->isOpen() && is_string($plain) && strlen($plain) === $length - SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES);

        return $plain;
    }

    /** Actual full-byte MIME inspection in RAM; no declared MIME or OS plaintext descriptor. */
    public function mimeType(): ?string
    {
        $this->authenticate();
        $plain = '';
        try {
            for ($index = 0; $index < $this->chunks(); $index++) {
                $frame = $this->frame($index);
                $plain .= $frame;
                sodium_memzero($frame);
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($plain);

            return is_string($mime) ? $mime : null;
        } catch (\Throwable) {
            throw new HttpException(503, 'Encrypted import intake is unavailable.');
        } finally {
            if ($plain !== '') {
                sodium_memzero($plain);
            }
        }
    }

    /** @internal Faithful virtual regular-file metadata from the actual measured input. */
    public function stat(): array
    {
        $this->assertSealed();
        $stat = fstat($this->handle);
        $stat[7] = $stat['size'] = $this->size;
        $stat[2] = $stat['mode'] = 0100600;

        return $stat;
    }

    /** @internal Reader ownership is weak, so a forgotten owner can still be destroyed. */
    public function attach(EncryptedIntakeStream $reader): void
    {
        self::require($this->isOpen() && count($this->readers) < 8);
        $this->readers[$reader] = true;
    }

    /** @internal */
    public function detach(EncryptedIntakeStream $reader): void
    {
        unset($this->readers[$reader]);
    }

    /** Key/stream revocation always happens, even if an owned ciphertext cannot be removed. */
    public function close(): bool
    {
        if ($this->closed) {
            return true;
        }
        $this->closed = true;
        unset(self::$registry[self::secret($this->capability)]);
        $key = $this->key?->getValue();
        $this->key = null;
        if (is_string($key)) {
            sodium_memzero($key);
        }
        // PHP can buffer bytes outside the userland wrapper. Close only this instance's real
        // resources as well as clearing its frames, so a retained handle cannot read that buffer.
        foreach (get_resources('stream') as $resource) {
            try {
                $wrapper = stream_get_meta_data($resource)['wrapper_data'] ?? null;
                if ($wrapper instanceof EncryptedIntakeStream && $wrapper->belongsTo($this)) {
                    fclose($resource);
                }
            } catch (\Throwable) {
                // Another stream may have become unavailable; never close an unverified resource.
            }
        }
        foreach ($this->readers as $reader => $unused) {
            $reader->invalidate();
        }
        $this->readers = new \WeakMap;
        $removed = true;
        try {
            if (isset($this->path)) {
                clearstatcache(true, $this->path);
            }
            if (isset($this->path) && (file_exists($this->path) || is_link($this->path))) {
                $stat = lstat($this->path);
                $removed = ! is_link($this->path) && is_array($stat)
                    && $stat['dev'] === ($this->identity['dev'] ?? null)
                    && $stat['ino'] === ($this->identity['ino'] ?? null)
                    && ($stat['mode'] & 0170000) === 0100000 && unlink($this->path);
            }
        } catch (\Throwable) {
            $removed = false;
        } finally {
            if (is_resource($this->handle)) {
                fclose($this->handle);
            }
            $this->handle = null;
        }

        return $removed;
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __debugInfo(): array
    {
        return ['size' => $this->size, 'open' => $this->isOpen()];
    }

    public function __serialize(): array
    {
        throw new RuntimeException('Encrypted import intake is not serializable.');
    }

    public function __unserialize(array $data): void
    {
        throw new RuntimeException('Encrypted import intake is not serializable.');
    }

    private function __clone() {}

    private static function register(): void
    {
        if (! self::$registered) {
            self::require(! in_array(self::SCHEME, stream_get_wrappers(), true) && stream_wrapper_register(self::SCHEME, EncryptedIntakeStream::class));
            self::$registered = true;
        }
    }

    private static function directory(string $directory): string
    {
        self::require(str_starts_with($directory, '/') && ! str_contains($directory, "\0") && ! str_contains($directory, '://')
            && ! in_array('..', explode('/', $directory), true) && $directory !== '/'
            && realpath(dirname($directory)) === dirname($directory));
        self::outsidePublic($directory);
        self::require(! is_link($directory));
        if (! file_exists($directory)) {
            self::require(mkdir($directory, 0700));
        }
        clearstatcache(true, $directory);
        self::require(is_dir($directory) && realpath($directory) === $directory && fileowner($directory) === posix_geteuid() && (fileperms($directory) & 0777) === 0700);

        return $directory;
    }

    /** Laravel deployments may symlink their trusted storage root to persistent private storage. */
    private static function defaultDirectory(): string
    {
        $lexical = storage_path('framework');
        self::outsidePublic($lexical.'/encrypted-imports');
        $parent = realpath($lexical);
        self::require(is_string($parent) && $parent !== '/' && is_dir($parent));

        return $parent.'/encrypted-imports';
    }

    private static function outsidePublic(string $directory): void
    {
        foreach ([public_path(), storage_path('app/public')] as $public) {
            foreach ([$public, realpath($public)] as $prefix) {
                if (is_string($prefix)) {
                    self::require($directory !== $prefix && ! str_starts_with($directory, rtrim($prefix, '/').'/'));
                }
            }
        }
    }

    private function assertSealed(): void
    {
        if (isset($this->path)) {
            clearstatcache(true, $this->path);
        }
        self::require($this->isOpen() && isset($this->path) && ! is_link($this->path) && realpath($this->path) === $this->path);
        $current = fstat($this->handle);
        $path = lstat($this->path);
        self::require(is_array($current) && is_array($path) && $current['dev'] === $this->identity['dev'] && $current['ino'] === $this->identity['ino']
            && $path['dev'] === $current['dev'] && $path['ino'] === $current['ino'] && ($current['mode'] & 0170000) === 0100000
            && ($current['mode'] & 0777) === 0600 && $current['uid'] === posix_geteuid()
            && $current['size'] === strlen(self::MAGIC) + 16 + $this->size + $this->chunks() * SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES);
        self::require(fseek($this->handle, 0) === 0 && $this->readExact(strlen(self::MAGIC) + 16) === self::MAGIC.$this->prefix);
    }

    private function chunks(): int
    {
        return (int) ceil($this->size / self::CHUNK);
    }

    private function aad(int $index): string
    {
        return self::MAGIC."\0".self::secret($this->capability)."\0".$this->size."\0".$index;
    }

    private function nonce(int $index): string
    {
        return $this->prefix.pack('N2', 0, $index);
    }

    private function write(string $cipher): void
    {
        $offset = 0;
        while ($offset < strlen($cipher)) {
            $written = fwrite($this->handle, substr($cipher, $offset));
            self::require(is_int($written) && $written > 0);
            $offset += $written;
        }
    }

    private function readExact(int $length): string
    {
        $cipher = '';
        while (strlen($cipher) < $length) {
            $chunk = fread($this->handle, $length - strlen($cipher));
            self::require(is_string($chunk) && $chunk !== '');
            $cipher .= $chunk;
        }

        return $cipher;
    }

    /** Native opaque holders also redact var_export, which ignores __debugInfo. */
    private static function secret(#[SensitiveParameter] ?SensitiveParameterValue $secret): string
    {
        $value = $secret?->getValue();
        self::require(is_string($value));

        return $value;
    }

    private static function require(bool $valid): void
    {
        if (! $valid) {
            throw new HttpException(503, 'Encrypted import intake is unavailable.');
        }
    }
}
