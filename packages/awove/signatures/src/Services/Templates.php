<?php

namespace Awove\Signatures\Services;

use Awove\Signatures\Access;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Each change appends a frozen version; requests always point to their original version. */
final class Templates
{
    public function create($user, array $input, UploadedFile $file): Template
    {
        $user = Access::authorize($user, 'templates.manage');
        $name = validator($input, ['name' => 'required|string|max:160'])->validate()['name'];
        $data = $this->data($input);
        $bytes = $this->upload($file);
        $pages = $this->inspect($bytes);
        $fields = app(Fields::class)->schema($data['fields'], $data['roles'], $pages);

        return DB::transaction(function () use ($user, $name, $data, $bytes, $pages, $fields) {
            $template = Template::create(['name' => $name, 'language' => $data['language'], 'created_by' => $user->id]);
            $this->append($user, $template, $data, $fields, $pages, $bytes);

            return $template->fresh();
        });
    }

    public function version($user, Template $template, array $input, ?UploadedFile $file = null): TemplateVersion
    {
        $user = Access::authorize($user, 'templates.manage');
        $base = validator($input, ['base_version_id' => 'required|integer|min:1'])->validate()['base_version_id'];
        $data = $this->data($input);
        // Parsing is bounded and happens before the transaction; the locked version is checked again below.
        $bytes = $file ? $this->upload($file) : null;
        $pages = $bytes === null ? null : $this->inspect($bytes);

        return DB::transaction(function () use ($user, $template, $base, $data, $bytes, $pages) {
            $template = Template::whereKey($template->id)->lockForUpdate()->firstOrFail();
            abort_if($template->archived_at !== null, 409, __('Archived templates cannot be changed.'));
            abort_unless((int) $template->current_version_id === (int) $base, 409, __('The template changed. Reload before saving a new version.'));
            $current = $template->currentVersion;
            $pages ??= $current->readiness['pages'];
            $fields = app(Fields::class)->schema($data['fields'], $data['roles'], $pages);

            return $this->append($user, $template, $data, $fields, $pages, $bytes, $current->artifact_id);
        });
    }

    public function duplicate($user, Template $template): Template
    {
        $user = Access::authorize($user, 'templates.manage');

        return DB::transaction(function () use ($user, $template) {
            $source = Template::whereKey($template->id)->lockForUpdate()->firstOrFail()->currentVersion;
            abort_unless($source !== null, 409);
            $copy = Template::create(['name' => mb_substr($template->name, 0, 140).' ('.__('Copy').')', 'language' => $source->language, 'created_by' => $user->id]);
            $version = TemplateVersion::create([...$source->only(['artifact_id', 'fields', 'roles', 'policy', 'consent_text', 'consent_version', 'document_type', 'language', 'readiness', 'retention_years', 'requires_specialist', 'requires_timestamp']), 'template_id' => $copy->id, 'version' => 1, 'created_by' => $user->id]);
            $copy->update(['version' => 1, 'current_version_id' => $version->id]);

            return $copy;
        });
    }

    public function archive($user, Template $template): void
    {
        Access::authorize($user, 'templates.manage');
        DB::transaction(function () use ($template) {
            $locked = Template::whereKey($template->id)->lockForUpdate()->firstOrFail();
            if ($locked->archived_at === null) {
                $locked->update(['archived_at' => now()]);
            }
        });
    }

    public function issues(TemplateVersion $version): array
    {
        $issues = [];
        foreach ($version->roles as $role) {
            if (! collect($version->fields)->contains(fn ($f) => $f['source'] === 'recipient' && $f['role'] === $role['key'] && $f['type'] === 'signature' && $f['required'])) {
                $issues[] = __('Every recipient needs a required signature field.');
                break;
            }
        }
        if ($version->template->archived_at) {
            $issues[] = __('This template has been archived.');
        }

        return $issues;
    }

    private function append($user, Template $template, array $data, array $fields, array $pages, ?string $bytes, ?string $existingArtifact = null): TemplateVersion
    {
        $number = $template->version + 1;
        $artifact = $bytes === null ? $existingArtifact : app(Artifacts::class)->put($bytes, 'template', revision: $number, templateId: $template->id)->id;
        $version = TemplateVersion::create([
            'template_id' => $template->id, 'version' => $number, 'artifact_id' => $artifact,
            'fields' => $fields, 'roles' => array_values(array_map(fn ($r) => ['key' => $r['key'], 'label' => $r['label'], 'order' => (int) $r['order']], $data['roles'])),
            'policy' => ['method' => $data['verification_policy'], 'reminders' => true], 'consent_text' => $data['consent_text'], 'consent_version' => $data['consent_version'],
            'document_type' => $data['document_type'], 'language' => $data['language'], 'readiness' => ['pages' => $pages],
            'retention_years' => $data['retention_years'], 'requires_specialist' => $data['requires_specialist'], 'requires_timestamp' => $data['requires_timestamp'], 'created_by' => $user->id,
        ]);
        $template->update(['version' => $number, 'current_version_id' => $version->id, 'language' => $data['language']]);

        return $version;
    }

    private function data(array $input): array
    {
        $input += ['fields' => [], 'retention_years' => config('signatures.default_retention_years', 1), 'requires_specialist' => false, 'requires_timestamp' => false];
        $data = validator($input, [
            'language' => ['required', Rule::in(['he', 'en'])], 'verification_policy' => ['required', Rule::in(['sms', 'email'])],
            'consent_text' => 'required|string|max:12000', 'consent_version' => 'required|string|max:80',
            'document_type' => ['required', Rule::in(['demo', 'general', 'brokerage', 'exclusivity'])],
            'retention_years' => 'required|integer|min:1|max:100', 'requires_specialist' => 'required|boolean', 'requires_timestamp' => 'required|boolean',
            'fields' => 'present|array|max:80', 'roles' => 'required|array|min:1|max:'.config('signatures.max_recipients', 8),
        ])->validate();
        if ($data['retention_years'] < Retention::minimum($data['document_type'])) {
            throw ValidationException::withMessages(['retention_years' => __('The retention period is below the configured document policy.')]);
        }
        foreach (['requires_specialist', 'requires_timestamp'] as $key) {
            $data[$key] = (bool) $data[$key];
        }

        return $data;
    }

    private function upload(UploadedFile $file): string
    {
        if (! $file->isValid() || $file->getSize() > config('signatures.max_pdf_bytes', 10485760)) {
            throw ValidationException::withMessages(['file' => __('Upload a PDF within the configured size limit.')]);
        }

        return $file->get();
    }

    private function inspect(string $bytes): array
    {
        try {
            $inspection = app(Pdf::class)->inspect($bytes);
            if (($inspection['page_count'] ?? 0) < 1 || $inspection['page_count'] > config('signatures.max_pages', 50)) {
                throw new \RuntimeException;
            }

            return $inspection['pages'];
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => __('The PDF could not be safely processed. Use a valid, unencrypted, static PDF.')]);
        }
    }
}
