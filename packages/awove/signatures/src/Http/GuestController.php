<?php

namespace Awove\Signatures\Http;

use Awove\Core\Installation;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Artifact;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\GuestAccess;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

/** No Inertia response and no CRM shared props on any recipient route. */
final class GuestController
{
    private const COOKIE = 'signature_access';

    private const CONTEXT = 'signing_session_id';

    public function invitation(string $id)
    {
        // Even a scanner following this opaque identifier learns no client/document context.
        return $this->page('invitation', ['invitationId' => $id]);
    }

    public function exchange(Request $request, string $id)
    {
        $request->validate(['token' => 'required|string|size:64']);
        $result = app(GuestAccess::class)->exchange($id, $request->string('token')->toString());

        return redirect($this->contextUrl($result['session']))->withCookie(cookie(self::COOKIE, $result['credential'], config('signatures.session_minutes', 20), '/sign', null, ! app()->environment('local', 'testing') || $request->isSecure(), true, false, 'strict'));
    }

    public function show(Request $request)
    {
        $session = $this->session($request, bootstrap: true);
        if (! $request->query->has(self::CONTEXT)) {
            return redirect($this->contextUrl($session));
        }
        $r = SignatureRequest::findOrFail($session->request_id);
        $p = Recipient::findOrFail($session->recipient_id);
        if (! $session->verified_at) {
            return $this->page('verify', ['session' => $session, 'destination' => app(GuestAccess::class)->masked($p), 'method' => $p->verification_method], $r->language);
        }
        $fields = array_values(array_filter($r->frozen_config['fields'], fn ($f) => $f['source'] === 'recipient' && $f['role'] === $p->role));

        return $this->page($session->purpose === 'copy' ? 'copy' : 'sign', ['record' => $r, 'recipient' => $p, 'session' => $session, 'fields' => $fields,
            'pages' => $r->frozen_config['pages'], 'consentText' => $r->frozen_config['consent_text'],
            'signingStep' => Recipient::where('request_id', $r->id)->where('signing_order', '<=', $p->signing_order)->count(),
            'signingTotal' => Recipient::where('request_id', $r->id)->count()], $r->language);
    }

    public function challenge(Request $request)
    {
        $session = $this->session($request);

        return $this->withinContext($session, function () use ($session) {
            app(GuestAccess::class)->challenge($session);

            return redirect($this->contextUrl($session))->with('status', __('Verification requested. Check the delivery channel.'));
        });
    }

    public function verify(Request $request)
    {
        $session = $this->session($request);

        return $this->withinContext($session, function () use ($request, $session) {
            $request->validate(['code' => 'required|string|size:6']);
            app(GuestAccess::class)->verify($session, $request->string('code')->toString());

            return redirect($this->contextUrl($session));
        });
    }

    public function accept(Request $request)
    {
        // A durable retry may use its own revoked session, but never a different tab's context.
        $session = $this->authenticatedSession($request);
        $this->assertContext($request, $session);
        abort_unless($session->purpose === 'signing', 403);

        return $this->withinContext($session, function () use ($request, $session) {
            $request->validate(['drawings' => 'nullable|array|max:80', 'drawings.*' => 'nullable|string|max:70000']);
            $input = $request->only(['values', 'consent', 'document_sha256']);
            $input['values'] ??= [];
            foreach ($request->input('drawings', []) as $key => $json) {
                if ($json !== null && $json !== '') {
                    try {
                        $points = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
                    } catch (\Throwable) {
                        abort(422);
                    }
                    $input['values'][$key] = $points;
                }
            }
            $a = app(Workflow::class)->accept($session, $input, ['ip' => $request->ip(), 'user_agent' => mb_substr($request->userAgent() ?? '', 0, 300)]);
            abort_unless(Acceptance::whereKey($a->id)->where('session_id', $session->id)->exists(), 409);

            return $this->page('accepted', [], SignatureRequest::findOrFail($session->request_id)->language);
        });
    }

    public function decline(Request $request)
    {
        $session = $this->session($request, true);

        return $this->withinContext($session, function () use ($request, $session) {
            $request->validate(['reason' => 'nullable|string|max:500']);
            abort_unless($session->purpose === 'signing', 403);
            app(Workflow::class)->decline($session, (string) $request->input('reason', ''));

            return $this->page('declined', [], SignatureRequest::findOrFail($session->request_id)->language);
        });
    }

    public function document(Request $request)
    {
        $s = $this->session($request, true);
        $r = SignatureRequest::findOrFail($s->request_id);
        $a = $s->purpose === 'copy' ? Artifact::where('request_id', $r->id)->where('kind', 'final')->firstOrFail() : Artifact::findOrFail($r->current_artifact_id);
        $bytes = app(Artifacts::class)->read($a);
        app(GuestAccess::class)->valid($s, true);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="agreement.pdf"']);
    }

    public function preview(Request $request, int $page)
    {
        $s = $this->session($request, true);
        $r = SignatureRequest::findOrFail($s->request_id);
        $a = $s->purpose === 'copy' ? Artifact::where('request_id', $r->id)->where('kind', 'final')->firstOrFail() : Artifact::findOrFail($r->current_artifact_id);
        $bytes = app(Pdf::class)->preview(app(Artifacts::class)->read($a), $page);
        app(GuestAccess::class)->valid($s, true);

        return response($bytes, 200, ['Content-Type' => 'image/png']);
    }

    private function session(Request $request, bool $verified = false, bool $bootstrap = false): SigningSession
    {
        $session = $this->authenticatedSession($request);
        $this->assertContext($request, $session, $bootstrap);
        app(GuestAccess::class)->valid($session, $verified);

        return $session;
    }

    private function authenticatedSession(Request $request): SigningSession
    {
        $credential = $request->cookie(self::COOKIE);
        abort_unless(is_string($credential) && preg_match('/^([a-f0-9-]{36})\.([a-f0-9]{64})$/D', $credential, $parts), 403);
        $session = SigningSession::findOrFail($parts[1]);
        abort_unless(hash_equals($session->token_hash, hash('sha256', $parts[2])), 403);
        app()->setLocale(SignatureRequest::findOrFail($session->request_id)->language);

        return $session;
    }

    private function assertContext(Request $request, SigningSession $session, bool $bootstrap = false): void
    {
        // This public identifier binds a tab to the separately authenticated cookie; it grants no access.
        $query = $request->query->all();
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            if ($bootstrap && ! array_key_exists(self::CONTEXT, $query)) {
                return;
            }
            $context = $query[self::CONTEXT] ?? null;
        } else {
            $body = $request->isJson() ? $request->json()->all() : $request->request->all();
            $context = $body[self::CONTEXT] ?? null;
        }
        abort_unless(is_string($context) && hash_equals($session->id, $context), 409, __('This invitation is unavailable.'));
        if (array_key_exists(self::CONTEXT, $query)) {
            abort_unless(is_string($query[self::CONTEXT]) && hash_equals($session->id, $query[self::CONTEXT]), 409, __('This invitation is unavailable.'));
        }
    }

    private function contextUrl(SigningSession $session): string
    {
        return '/sign?'.http_build_query([self::CONTEXT => $session->id]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function withinContext(SigningSession $session, callable $action): mixed
    {
        try {
            return $action();
        } catch (ValidationException $exception) {
            // Referrer-Policy is no-referrer, and the shared browser's previous URL can belong to another tab.
            $exception->redirectTo($this->contextUrl($session));
            throw $exception;
        }
    }

    private function page(string $step, array $data = [], ?string $language = null)
    {
        $language ??= Installation::manifest()['locale'];

        return response()->view('signatures::recipient', ['step' => $step, 'language' => $language, 'theme' => Installation::manifest()['theme'], 'label' => fn ($s) => Lang::get($s, [], $language), ...$data]);
    }
}
