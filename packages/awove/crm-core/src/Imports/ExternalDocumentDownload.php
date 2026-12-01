<?php

namespace Awove\Core\Imports;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Native encrypted intake owns scratch bytes; no URL or provider ID is serialized here. */
final class ExternalDocumentDownload
{
    private function __construct(private EncryptedIntake $intake, private string $originalDigest) {}

    public static function fetch(ExternalDocumentOriginal $original, ExternalDocumentProvider $provider, HttpsFileTransport $transport): self
    {
        $bytes = '';
        try {
            $provider->authorizeRoute($original->url());
            $bytes = $transport->downloadUrl($original->url(), $provider->hosts(), 104857600);

            // The label makes no assertion about an unavailable remote original filename or author.
            return new self(EncryptedIntake::fromBytes($bytes, 'External document.pdf'), $original->digest());
        } catch (AuthorizationException) {
            throw new AuthorizationException('External document route is not authorized.');
        } catch (HttpExceptionInterface) {
            abort(403, 'External document route is not authorized.');
        } catch (\Throwable) {
            throw new ExternalDocumentFailed('source_transfer_failed');
        } finally {
            if ($bytes !== '') {
                sodium_memzero($bytes);
            }
        }
    }

    public function file(): UploadedFile
    {
        return $this->intake->file();
    }

    public function digest(): string
    {
        return $this->originalDigest;
    }

    public function close(): bool
    {
        return $this->intake->close();
    }

    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new \LogicException('External downloads cannot be serialized.');
    }
}
