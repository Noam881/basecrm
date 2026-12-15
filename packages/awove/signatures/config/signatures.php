<?php

return [
    'invitation_days' => (int) env('SIGNATURES_INVITATION_DAYS', 7),
    'session_minutes' => (int) env('SIGNATURES_SESSION_MINUTES', 20),
    'otp_minutes' => (int) env('SIGNATURES_OTP_MINUTES', 5),
    'otp_attempts' => (int) env('SIGNATURES_OTP_ATTEMPTS', 5),
    'otp_resend_seconds' => (int) env('SIGNATURES_OTP_RESEND_SECONDS', 60),
    'reminder_hours' => (int) env('SIGNATURES_REMINDER_HOURS', 48),
    'reminders_enabled' => (bool) env('SIGNATURES_REMINDERS_ENABLED', true),
    'processing_retry_minutes' => 15,
    'copy_days' => (int) env('SIGNATURES_COPY_DAYS', 30),
    'default_retention_years' => (int) env('SIGNATURES_DEFAULT_RETENTION_YEARS', 1),
    // Provisional first-business preset; deployments may replace document-type policy after review.
    'jurisdiction' => env('SIGNATURES_JURISDICTION', 'IL'),
    'minimum_retention_years' => ['demo' => 1, 'general' => 1, 'brokerage' => 7, 'exclusivity' => 7],
    'max_pdf_bytes' => 10485760,
    'max_pages' => 50,
    'max_recipients' => 8,
    'artifact_disk' => env('SIGNATURES_ARTIFACT_DISK', 'local'),
    'pdf_command' => json_decode((string) env('SIGNATURES_PDF_COMMAND', '[]'), true) ?: [],
    'pdf_python' => env('SIGNATURES_PDF_PYTHON', '/usr/bin/python3'),
    'pdf_sandboxed' => (bool) env('SIGNATURES_PDF_SANDBOXED', false),
    'resend_webhook_secret' => env('SIGNATURES_RESEND_WEBHOOK_SECRET'),
    'seal_key_path' => env('SIGNATURES_SEAL_KEY_PATH'),
    'seal_public_fingerprint' => env('SIGNATURES_SEAL_PUBLIC_FINGERPRINT'),
    'seal_historical_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGNATURES_SEAL_HISTORICAL_FINGERPRINTS', ''))))),
];
