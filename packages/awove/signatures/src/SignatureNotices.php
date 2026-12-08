<?php

namespace Awove\Signatures;

use Awove\Core\Contracts\ReminderSource;
use Awove\Signatures\Models\EvidenceEvent;
use Awove\Signatures\Models\SignatureRequest;

/** Shared CRM notices store only event references; previews are freshly scoped. */
final class SignatureNotices implements ReminderSource
{
    private const EVENTS = ['completed', 'declined', 'expired', 'delivery_failed', 'delivery_bounced', 'finalization_failed'];

    public function module(): string
    {
        return 'signatures';
    }

    public function key(): string
    {
        return 'events';
    }

    public function due(): iterable
    {
        foreach (EvidenceEvent::whereIn('event', self::EVENTS)->cursor() as $event) {
            $r = SignatureRequest::find($event->request_id);
            if ($r && $this->current($event->id, $r->created_by)) {
                yield ['record_id' => $event->id, 'version' => 1, 'user_id' => $r->created_by];
            }
        }
    }

    public function current(int $recordId, int $recipientId): ?array
    {
        $user = config('auth.providers.users.model')::find($recipientId);
        if (! Access::available($user)) {
            return null;
        }
        $event = EvidenceEvent::find($recordId);
        if (! $event || ! in_array($event->event, self::EVENTS)) {
            return null;
        }
        $r = Access::requests($user)->whereKey($event->request_id)->where('created_by', $recipientId)->first();
        if (! $r) {
            return null;
        }
        $label = match ($event->event) {
            'completed' => __('Signing completed'), 'declined' => __('Signing declined'), 'expired' => __('Signing expired'), 'delivery_failed', 'delivery_bounced' => __('Signing delivery failed'), default => __('Signing finalization needs attention')
        };

        return ['version' => 1, 'title' => $label.': '.$r->title, 'href' => '/signatures/requests/'.$r->id];
    }
}
