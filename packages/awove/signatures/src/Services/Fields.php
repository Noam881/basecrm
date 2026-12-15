<?php

namespace Awove\Signatures\Services;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The same bounded schema controls visual placement, preparation and final acceptance. */
final class Fields
{
    public const SOURCES = ['sender', 'recipient', 'contact.name', 'contact.email', 'contact.phone', 'company.name', 'company.email', 'company.phone', 'company.registration_number', 'lead.title'];

    public function schema(array $fields, array $roles, array $pages): array
    {
        validator(['fields' => $fields, 'roles' => $roles], [
            'roles' => 'required|array|min:1|max:8', 'roles.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/D', 'distinct'],
            'roles.*.label' => 'required|string|max:80', 'roles.*.order' => 'required|integer|min:1|max:8|distinct',
            'fields' => 'present|array|max:80', 'fields.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,59}$/D', 'distinct'],
            'fields.*.label' => 'required|string|max:120', 'fields.*.type' => ['required', Rule::in(['text', 'multiline', 'date', 'checkbox', 'signature', 'initials'])],
            'fields.*.source' => ['required', Rule::in(self::SOURCES)], 'fields.*.role' => ['nullable', Rule::in(array_column($roles, 'key'))],
            'fields.*.required' => 'required|boolean', 'fields.*.page' => 'required|integer|min:1|max:'.max(1, count($pages)),
            'fields.*.x' => 'required|numeric|min:0|max:1', 'fields.*.y' => 'required|numeric|min:0|max:1',
            'fields.*.width' => 'required|numeric|min:0.02|max:1', 'fields.*.height' => 'required|numeric|min:0.01|max:1',
            'fields.*.font_size' => 'required|integer|min:8|max:32',
        ])->validate();
        foreach ($fields as $field) {
            if ($field['x'] + $field['width'] > 1.00001 || $field['y'] + $field['height'] > 1.00001
                || ($field['source'] === 'recipient' && empty($field['role']))
                || (in_array($field['type'], ['signature', 'initials']) && $field['source'] !== 'recipient')) {
                throw ValidationException::withMessages(['fields' => __('Invalid field bounds or recipient assignment.')]);
            }
        }

        return array_map(function ($f) {
            $field = array_intersect_key($f, array_flip(['key', 'label', 'type', 'source', 'role', 'required', 'page', 'x', 'y', 'width', 'height', 'font_size']));
            // Multipart forms contain strings; canonical types must survive reload and strict page matching.
            $field['page'] = (int) $field['page'];
            $field['font_size'] = (int) $field['font_size'];
            $field['required'] = (bool) $field['required'];
            foreach (['x', 'y', 'width', 'height'] as $key) {
                $field[$key] = (float) $field[$key];
            }

            return $field;
        }, $fields);
    }

    public function values(array $fields, #[\SensitiveParameter] array $values, ?string $role = null, bool $required = true): array
    {
        $allowed = array_values(array_filter($fields, fn ($f) => $role === null ? $f['source'] !== 'recipient' : $f['source'] === 'recipient' && $f['role'] === $role));
        if (array_diff(array_keys($values), array_column($allowed, 'key'))) {
            throw ValidationException::withMessages(['values' => __('Only assigned fields may be submitted.')]);
        }
        $result = [];
        foreach ($allowed as $field) {
            $v = $values[$field['key']] ?? null;
            if ($required && $field['required'] && ($v === null || $v === '' || ($field['type'] === 'checkbox' && ! in_array($v, [true, 1, '1'], true)))) {
                throw ValidationException::withMessages(['values.'.$field['key'] => __('This field is required.')]);
            }
            if ($v === null || $v === '') {
                continue;
            }
            if ($field['type'] === 'checkbox') {
                validator(['value' => $v], ['value' => 'boolean'])->validate();
                $result[$field['key']] = (bool) $v;
            } elseif (in_array($field['type'], ['signature', 'initials'])) {
                // Typed text or normalized points only. Never accept SVG, HTML, raster data URLs or stroke timing.
                if (is_string($v)) {
                    validator(['value' => $v], ['value' => 'required|string|max:120|not_regex:/[<>\x00-\x1F]/u'])->validate();
                    $result[$field['key']] = $v;
                } elseif (is_array($v) && array_key_exists('strokes', $v)) {
                    validator(['value' => $v], ['value' => 'required|array:strokes', 'value.strokes' => 'required|array|min:1|max:30',
                        'value.strokes.*' => 'required|array|min:2|max:2000', 'value.strokes.*.*' => 'array|size:2',
                        'value.strokes.*.*.0' => 'required|numeric|min:0|max:1', 'value.strokes.*.*.1' => 'required|numeric|min:0|max:1'])->validate();
                    if (array_sum(array_map('count', $v['strokes'])) > 2000) {
                        throw ValidationException::withMessages(['values.'.$field['key'] => __('The drawing contains too many points.')]);
                    }
                    $result[$field['key']] = $v;
                } else {
                    validator(['value' => $v], ['value' => 'required|array|min:2|max:2000', 'value.*' => 'array|size:2', 'value.*.0' => 'numeric|min:0|max:1', 'value.*.1' => 'numeric|min:0|max:1'])->validate();
                    $result[$field['key']] = $v;
                }
            } else {
                validator(['value' => $v], ['value' => ['required', 'string', 'max:'.($field['type'] === 'multiline' ? 2000 : 240), 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', ...($field['type'] === 'date' ? ['date_format:Y-m-d'] : [])]])->validate();
                $result[$field['key']] = $v;
            }
        }

        return $result;
    }
}
