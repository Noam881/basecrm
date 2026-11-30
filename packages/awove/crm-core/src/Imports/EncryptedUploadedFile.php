<?php

namespace Awove\Core\Imports;

use Illuminate\Http\UploadedFile;
use SensitiveParameter;

/** Trusted server import only. Native validation, real bytes and final storage still decide acceptance. */
final class EncryptedUploadedFile extends UploadedFile
{
    /** @internal Only a live authenticated intake can construct a readable upload. */
    public function __construct(private EncryptedIntake $intake, #[SensitiveParameter] string $filename)
    {
        parent::__construct($intake->uri(), $filename, null, UPLOAD_ERR_OK, true);
    }

    public function getRealPath(): string|false
    {
        return $this->intake->isOpen() ? $this->getPathname() : false;
    }

    public function getMimeType(): ?string
    {
        return $this->intake->mimeType();
    }

    public function __debugInfo(): array
    {
        return ['open' => $this->intake->isOpen()];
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
}
