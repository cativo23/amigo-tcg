@component('mail.layouts.branded', [
    'preheader' => 'Confirm your email address for '.config('brand.name').'. The link works for '.$minutes.' minutes.',
    'actionUrl' => $url,
    'actionText' => 'Confirm my email address',
    'footer' => 'You’re getting this because this address was used to create or update an '.config('brand.name').' account.',
])
    <h1 style="margin:0 0 14px; font-size:22px; line-height:1.25; font-weight:800;">Confirm your email address</h1>
    <p style="margin:0 0 12px;">Use the button below to confirm this is your address. Your collection opens once it is confirmed.</p>
    <p style="margin:0; color:#6d6c62;">The link works for <strong style="color:#141412;">{{ $minutes }} minutes</strong>; you can ask for a new one from the app. If you didn’t create an account, ignore this email.</p>
@endcomponent
