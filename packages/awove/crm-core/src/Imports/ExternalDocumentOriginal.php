<?php

namespace Awove\Core\Imports;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** The original stays in its owning private source store. This capability has only a bounded RAM lifetime. */
final readonly class ExternalDocumentOriginal
{
    private function __construct(private \SensitiveParameterValue $location, private string $fingerprint) {}

    public static function fromJson(#[\SensitiveParameter] string $raw): self
    {
        abort_unless(strlen($raw) <= 1048576 && mb_check_encoding($raw, 'UTF-8'), 422, 'Invalid original document link.');
        try {
            $object = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
            abort_unless($object instanceof \stdClass, 422, 'Invalid original document link.');
            // Typed link objects have scalar members only. Tokenize their exact lexical member names
            // to reject duplicate names (including escaped aliases) before PHP can collapse them.
            $string = '"(?:[^"\\\\\x00-\x1f]|\\\\(?:["\\\\\/bfnrt]|u[0-9A-Fa-f]{4}))*"';
            abort_unless(preg_match('/^\s*\{(.*)\}\s*$/sD', $raw, $outer) === 1, 422, 'Invalid original document link.');
            $body = $outer[1];
            $offset = 0;
            $seen = [];
            while ($offset < strlen($body)) {
                abort_unless(preg_match('/\G\s*('.$string.')\s*:\s*('.$string.'|null)\s*(,|$)/s', $body, $m, 0, $offset) === 1,
                    422, 'Invalid original document link.');
                $key = json_decode($m[1], true, 8, JSON_THROW_ON_ERROR);
                abort_unless(in_array($key, ['url', 'text', 'changed_at'], true) && ! isset($seen[$key]), 422, 'Invalid original document link.');
                $seen[$key] = true;
                $offset += strlen($m[0]);
                abort_unless($m[3] !== ',' || trim(substr($body, $offset)) !== '', 422, 'Invalid original document link.');
            }
            $url = $object->url ?? null;
            abort_unless(is_string($url) && $url !== '' && strlen($url) <= 16384 && ! preg_match('/[\x00-\x20\x7f\\\\]/', $url), 422, 'Invalid original document link.');

            return new self(new \SensitiveParameterValue($url), hash_hmac('sha256', "external-link:v1\0".$raw, app('encrypter')->getKey()));
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable) {
            abort(422, 'Invalid original document link.');
        }
    }

    public function url(): string
    {
        return $this->location->getValue();
    }

    public function digest(): string
    {
        return $this->fingerprint;
    }

    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new \LogicException('External link capabilities cannot be serialized.');
    }
}
