<!doctype html>
<html lang="{{ $language }}" dir="{{ $language === 'he' ? 'rtl' : 'ltr' }}" data-crm-theme="{{ $theme }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>{{ $label('Document signing') }}</title>
@php
    // Vite resolves development path-repository symlinks; mirrored production packages keep vendor paths.
    $portal = substr(realpath(base_path('vendor/awove/signatures/resources/js/portal.ts')), strlen(realpath(base_path())) + 1);
    $portal = str_replace(DIRECTORY_SEPARATOR, '/', $portal);
@endphp
@vite(['resources/css/app.css', $portal])
</head>
<body><main class="crm signature-recipient crm-flow">
<h1>{{ $label('Document signing') }}</h1>
@if($errors->any())<div class="crm-notice" role="alert" tabindex="-1">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if(session('status'))<p class="crm-notice" role="status">{{ session('status') }}</p>@endif
@if($step === 'invitation')
<section class="crm-card crm-flow"><h2>{{ $label('Private signing invitation') }}</h2>
<p>{{ $label('Opening this page does not sign a document. Continue only if this invitation was intended for you.') }}</p>
<form autocomplete="off" class="crm-form" method="post" action="/sign/invitation/{{ $invitationId }}" data-invitation-form>@csrf
<input type="hidden" name="token" data-invitation-token>
<p data-link-error hidden role="alert">{{ $label('Reopen the complete personal link from your email.') }}</p>
<div class="crm-form-action"><button class="crm-button" type="submit">{{ $label('Continue to verification') }}</button></div></form></section>
@elseif($step === 'verify')
<section class="crm-card crm-flow"><h2>{{ $label('Verify your access') }}</h2>
<p>{{ $label('Verification destination') }}: <bdi>{{ $destination }}</bdi></p>
<p>{{ $label($method === 'email' ? 'Email verification confirms access to this mailbox. It is not independent identity or authority verification.' : 'Enter the SMS code sent to the configured phone number.') }}</p>
<form autocomplete="off" class="crm-form" method="post" action="/sign/challenge?signing_session_id={{ $session->id }}">@csrf
<input type="hidden" name="signing_session_id" value="{{ $session->id }}">
<div class="crm-form-action"><button type="submit" class="crm-secondary">{{ $label('Send verification code') }}</button></div></form>
<form autocomplete="off" class="crm-form" method="post" action="/sign/verify?signing_session_id={{ $session->id }}">@csrf
<input type="hidden" name="signing_session_id" value="{{ $session->id }}">
<div class="crm-field"><label class="crm-label" for="verification-code">{{ $label('Verification code') }}</label>
<input class="crm-input" id="verification-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required dir="ltr"></div>
<div class="crm-form-action"><button class="crm-button" type="submit">{{ $label('Verify and review') }}</button></div></form></section>
@elseif($step === 'sign' || $step === 'copy')
<section class="crm-card crm-flow"><h2><bdi>{{ $record->title }}</bdi></h2>
<p>{{ $record->frozen_config['sender']['business'] }} · <bdi>{{ $recipient->name }}</bdi></p>
@if($step === 'sign')<p>{{ $label('Signing progress') }}: {{ $signingStep }} / {{ $signingTotal }}</p>@endif
<p>{{ $label('Asserted signing capacity') }}: {{ $recipient->asserted_capacity }}</p>
<p>{{ $label('Stated authority is not independently verified.') }}</p>
<a class="crm-secondary" href="/sign/document?signing_session_id={{ $session->id }}">{{ $label('Download agreement') }}</a>
@if($step === 'sign')<p>{{ $label('Review the full agreement. Signing below is the final acceptance action.') }}</p>@endif
</section>
<div class="signature-document-pages">@foreach($pages as $page)
<figure><img src="/sign/pages/{{ $page['page'] }}?signing_session_id={{ $session->id }}" alt="{{ $label('Document page') }} {{ $page['page'] }}" loading="{{ $loop->first ? 'eager' : 'lazy' }}"><figcaption>{{ $label('Page') }} {{ $page['page'] }}</figcaption></figure>
@endforeach</div>
@if($step === 'sign')
<form autocomplete="off" class="crm-card crm-form" action="/sign/accept?signing_session_id={{ $session->id }}" method="post" data-signing-form>@csrf
<input type="hidden" name="signing_session_id" value="{{ $session->id }}">
<input type="hidden" name="document_sha256" value="{{ $session->document_sha256 }}">
<h2>{{ $label('Your assigned fields') }}</h2>
@foreach($fields as $field)
<div class="crm-field"><label class="crm-label" for="field-{{ $field['key'] }}">{{ $field['label'] }} @if($field['required'])*@endif · {{ $label('Page') }} {{ $field['page'] }}</label>
@if($field['type'] === 'signature' || $field['type'] === 'initials')
@php
    $geometry = collect($pages)->firstWhere('page', $field['page']);
    $ratio = ($field['height'] * $geometry['height']) / ($field['width'] * $geometry['width']);
    $canvasWidth = max(16, (int) round(min(800, 1600 / $ratio)));
    $canvasHeight = max(1, (int) round($canvasWidth * $ratio));
@endphp
<input class="crm-input" id="field-{{ $field['key'] }}" name="values[{{ $field['key'] }}]" type="text" maxlength="120" autocomplete="off" placeholder="{{ $label('Type your signature or draw below') }}" @required($field['required']) data-signature-text="{{ $field['key'] }}">
<div class="crm-form">
<canvas class="signature-drawing" width="{{ $canvasWidth }}" height="{{ $canvasHeight }}" tabindex="0" aria-label="{{ $label('Optional drawn signature. Typing above is also available.') }}" data-signature-width="{{ $field['width'] * $geometry['width'] }}" data-signature-canvas="{{ $field['key'] }}"></canvas>
<input type="hidden" name="drawings[{{ $field['key'] }}]" data-signature-points="{{ $field['key'] }}">
<div class="crm-form-action"><button type="button" class="crm-secondary" data-signature-clear="{{ $field['key'] }}">{{ $label('Clear drawing') }}</button></div>
</div>
@elseif($field['type'] === 'checkbox')
<input type="hidden" name="values[{{ $field['key'] }}]" value="0"><input id="field-{{ $field['key'] }}" type="checkbox" name="values[{{ $field['key'] }}]" value="1" @required($field['required'])>
@elseif($field['type'] === 'multiline')
<textarea class="crm-input" id="field-{{ $field['key'] }}" name="values[{{ $field['key'] }}]" maxlength="2000" @required($field['required'])></textarea>
@else
<input class="crm-input" id="field-{{ $field['key'] }}" name="values[{{ $field['key'] }}]" type="{{ $field['type'] === 'date' ? 'date' : 'text' }}" maxlength="240" @required($field['required'])>
@endif</div>
@endforeach
<div class="crm-flow"><h2>{{ $label('Signing consent') }}</h2><p class="signature-consent">{{ $consentText }}</p>
<label><input type="checkbox" name="consent" value="1" required> {{ $label('I have reviewed this document and consent to sign it electronically using the fields above.') }}</label>
<p>{{ $label('Scrolling, verification and drawing alone do not constitute acceptance.') }}</p></div>
<div class="crm-form-action"><button class="crm-button" type="submit">{{ $label('Confirm and sign') }}</button></div></form>
<details class="crm-card"><summary>{{ $label('Decline this request') }}</summary><form autocomplete="off" class="crm-form" method="post" action="/sign/decline?signing_session_id={{ $session->id }}">@csrf
<input type="hidden" name="signing_session_id" value="{{ $session->id }}">
<div class="crm-field"><label class="crm-label" for="decline-reason">{{ $label('Optional reason') }}</label><textarea class="crm-input" id="decline-reason" name="reason" maxlength="500"></textarea></div>
<div class="crm-form-action"><button class="crm-secondary" type="submit">{{ $label('Decline and stop signing') }}</button></div></form></details>
@else<p class="crm-notice">{{ $label('This is your stored completed copy. Signing authority has ended.') }}</p>@endif
@elseif($step === 'accepted')
<section class="crm-card crm-flow"><h2>{{ $label('Your signature was recorded') }}</h2><p>{{ $label('You do not need to sign again. A completed copy will be sent after all required signers finish and the files are finalized.') }}</p></section>
@elseif($step === 'declined')
<section class="crm-card crm-flow"><h2>{{ $label('Request declined') }}</h2><p>{{ $label('Further signing has stopped. Any earlier signatures and evidence are retained.') }}</p></section>
@endif
</main></body></html>
