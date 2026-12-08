<!doctype html>
<html lang="{{ $language }}" dir="{{ $language === 'he' ? 'rtl' : 'ltr' }}"><body>
<h1>{{ $business }}</h1><h2>{{ $subject }}</h2><p>{{ $name }}</p>
@if($code)
<p>{{ $label('Enter this code only on the signing page you opened.') }}</p>
<p dir="ltr"><strong>{{ $code }}</strong></p>
<p>{{ $label('The code expires in :minutes minutes. Do not share it.', ['minutes' => config('signatures.otp_minutes', 5)]) }}</p>
@else
<p>{{ $label($kind === 'copy' ? 'Retrieve your stored completed agreement. This does not reopen signing.' : 'Open this private invitation and verify your access before reviewing the document.') }}</p>
<p><a href="{{ $url }}">{{ $label($kind === 'copy' ? 'Get completed copy' : 'Review invitation') }}</a></p>
<p>{{ $label('Do not forward this personal link. Opening it does not sign the document.') }}</p>
@endif
</body></html>
