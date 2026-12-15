<?php

namespace Awove\Signatures\Http;

use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Services\Evidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Resend\WebhookSignature;

final class WebhookController
{
    public function __invoke(Request $request)
    {
        $secret = (string) config('signatures.resend_webhook_secret', '');
        abort_unless($secret !== '' && strlen($request->getContent()) <= 65536, 403);
        try {
            $valid = WebhookSignature::verify($request->getContent(), ['svix-id' => $request->header('svix-id'), 'svix-timestamp' => $request->header('svix-timestamp'), 'svix-signature' => $request->header('svix-signature')], $secret, 300);
        } catch (\Throwable) {
            $valid = false;
        }
        abort_unless($valid, 403);
        $payload = $request->json()->all();
        $type = $payload['type'] ?? '';
        $id = $payload['data']['email_id'] ?? null;
        if (! in_array($type, ['email.delivered', 'email.bounced', 'email.failed']) || ! is_string($id)) {
            return response()->noContent();
        }
        $d = Delivery::where('provider', 'resend')->where('provider_message_id', $id)->first();
        // A provider callback can beat the send response. A signed outbox tag correlates it
        // without dropping delivery evidence or repeatedly failing unrelated CRM messages.
        if (! $d) {
            $tags = $payload['data']['tags'] ?? [];
            $key = is_array($tags) ? ($tags['base_signature_outbox'] ?? null) : null;
            if ($key === null && is_array($tags)) {
                foreach ($tags as $tag) {
                    if (is_array($tag) && ($tag['name'] ?? null) === 'base_signature_outbox') {
                        $key = $tag['value'] ?? null;
                    }
                }
            }
            if (is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key)) {
                $d = Delivery::where('idempotency_key', $key)->first();
            }
        }
        if (! $d) {
            return response()->noContent();
        }
        DB::transaction(function () use ($d, $type, $request, $id) {
            $r = SignatureRequest::whereKey($d->request_id)->lockForUpdate()->firstOrFail();
            $delivery = Delivery::whereKey($d->id)->lockForUpdate()->firstOrFail();
            abort_if($delivery->provider_message_id !== null && $delivery->provider_message_id !== $id, 409);
            if (EvidenceEvent::where('request_id', $r->id)->where('details->webhook_id', $request->header('svix-id'))->exists()) {
                return;
            }
            $status = match ($type) {
                'email.delivered' => 'delivered', 'email.bounced' => 'bounced', default => 'failed'
            };
            $delivery->update(['provider' => 'resend', 'provider_message_id' => $id, 'status' => $status, $status.'_at' => now(),
                'secret_payload' => [], 'lease_token' => null, 'lease_expires_at' => null, 'next_attempt_at' => null]);
            app(Evidence::class)->append($r, 'delivery_'.$status, ['delivery_id' => $delivery->id, 'webhook_id' => $request->header('svix-id')], $delivery->recipient_id);
        });

        return response()->noContent();
    }
}
