<?php

namespace Awove\Vault\Imports\Board;

use Awove\Core\Imports\SourceActivityEnvelope;
use Awove\Vault\Schema;

/** Pure native encoding, without source authorization or any filesystem staging. */
final class NoteCodec
{
    public static function encode(#[\SensitiveParameter] array $stored): array
    {
        $fields = [];
        foreach (str_split(base64_encode(SourceActivityEnvelope::json($stored)), 90000) as $index => $chunk) {
            $fields[] = ['id' => 'board.part'.$index, 'label' => 'Protected board discussion', 'type' => 'secret_multiline', 'value' => $chunk, 'order' => $index, 'hidden' => true];
        }

        return Schema::payload(['fields' => $fields, 'notes' => '']);
    }

    public static function decode(#[\SensitiveParameter] array $native): array
    {
        $encoded = '';
        foreach ($native['fields'] ?? [] as $field) {
            abort_unless(is_string($field['value'] ?? null), 409);
            $encoded .= $field['value'];
        }
        $bytes = base64_decode($encoded, true);
        abort_unless(is_string($bytes) && base64_encode($bytes) === $encoded, 409);
        $stored = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        abort_unless(is_array($stored) && self::encode($stored) === $native, 409);

        return $stored;
    }
}
