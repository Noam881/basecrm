<?php

namespace Awove\Signatures\Services;

use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

/** A byte-only boundary. Private PDF contents never become command arguments or temporary files. */
class Pdf
{
    public function inspect(#[\SensitiveParameter] string $bytes): array
    {
        return $this->run(['operation' => 'inspect', 'pdf' => base64_encode($bytes)]);
    }

    public function render(#[\SensitiveParameter] string $bytes, array $fields, #[\SensitiveParameter] array $values): string
    {
        return $this->bytes($this->run(['operation' => 'render', 'pdf' => base64_encode($bytes), 'fields' => $fields, 'values' => $values]));
    }

    public function preview(#[\SensitiveParameter] string $bytes, int $page = 1): string
    {
        return $this->bytes($this->run(['operation' => 'preview', 'pdf' => base64_encode($bytes), 'page' => $page]));
    }

    public function preflight(): array
    {
        return $this->run(['operation' => 'preflight']);
    }

    public function ready(): bool
    {
        try {
            return $this->preflight()['ready'] === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function bytes(array $result): string
    {
        $bytes = base64_decode($result['bytes'] ?? '', true);
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['pdf' => __('The PDF worker returned an invalid result.')]);
        }

        return $bytes;
    }

    private function run(#[\SensitiveParameter] array $input): array
    {
        $command = config('signatures.pdf_command', []);
        if (is_string($command)) {
            $command = json_decode($command, true);
        }
        if (! is_array($command) || empty($command)) {
            if (! app()->environment(['local', 'testing'])) {
                throw ValidationException::withMessages(['pdf' => __('The isolated PDF runtime is not configured.')]);
            }
            $command = [(string) config('signatures.pdf_python', 'python3'), __DIR__.'/../../tools/pdf_worker.py'];
        } elseif (! app()->environment(['local', 'testing']) && ! config('signatures.pdf_sandboxed', false)) {
            throw ValidationException::withMessages(['pdf' => __('The PDF process sandbox has not been confirmed.')]);
        }
        foreach ($command as $part) {
            if (! is_string($part) || $part === '' || str_contains($part, "\0")) {
                throw new \RuntimeException('Invalid PDF worker command configuration.');
            }
        }
        $process = new Process($command, null, [
            // Do not pass APP_KEY, database credentials, tokens or other application environment to native parsers.
            'PATH' => '/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin',
            'LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8',
        ], json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 35);
        // Symfony ordinarily inherits the parent environment; explicitly remove every inherited variable.
        $environment = array_fill_keys(array_unique([...array_keys(getenv() ?: []), ...array_keys($_ENV), ...array_keys($_SERVER)]), false);
        $process->setEnv(array_merge($environment, $process->getEnv()));
        $output = '';
        try {
            $process->run(function ($type, $buffer) use (&$output, $process) {
                if ($type === Process::OUT) {
                    $output .= $buffer;
                    if (strlen($output) > 40 * 1024 * 1024) {
                        $process->stop(0);
                        throw new \RuntimeException('PDF worker output limit exceeded.');
                    }
                    $process->clearOutput();
                } else {
                    $process->clearErrorOutput();
                }
                // Intentionally discard stderr: malformed documents may disclose document strings there.
            });
            $decoded = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['pdf' => __('The isolated PDF runtime failed or exceeded its time limit.')]);
        }
        if (! $process->isSuccessful() || ($decoded['ok'] ?? false) !== true || ! is_array($decoded['result'] ?? null)) {
            $messages = [
                'OVERFLOW' => __('Text does not fit its field. Enlarge the field or edit the value.'),
                'GLYPH' => __('A field contains characters missing from the installed PDF fonts.'),
                'FORM' => __('Interactive PDF forms are not supported. Export a static PDF first.'),
                'ENCRYPTED' => __('Encrypted or password-protected PDFs are not supported.'),
                'ACTIVE' => __('Active content, attachments and existing digital signatures are not supported.'),
                'SIGNED' => __('Previously digitally signed PDFs cannot be altered.'),
                'DEPENDENCY' => __('The PDF dependencies are missing or do not match the reviewed lock file.'),
                'FONT' => __('The pinned PDF fonts are missing or changed.'),
                'FIELD' => __('The PDF fields or their values are invalid.'),
            ];
            throw ValidationException::withMessages(['pdf' => $messages[$decoded['code'] ?? ''] ?? __('The PDF could not be safely processed. Export a static PDF and try again.')]);
        }

        return $decoded['result'];
    }
}
