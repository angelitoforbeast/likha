<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  {{-- Spec 454: the public pages the Meta app needs (privacy policy, data deletion instructions, deletion status).
       The wording is a placeholder: the owner writes the final text before the app goes live. --}}
  <title>{{ ['privacy' => 'Privacy policy', 'deletion' => 'Data deletion', 'status' => 'Data deletion status'][$kind] }} · {{ config('app.name') }}</title>
  <style>
    body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color:#0f172a; max-width:720px; margin:40px auto; padding:0 20px; line-height:1.55; }
    h1 { font-size:22px; } p, li { font-size:15px; color:#334155; } code { background:#f1f5f9; padding:1px 6px; border-radius:4px; }
    .note { background:#fef3c7; color:#92400e; padding:10px 14px; border-radius:8px; font-size:13px; }
  </style>
</head>
<body>
@if ($kind === 'privacy')
  <h1>Privacy policy</h1>
  <p class="note">Placeholder text: to be replaced with the final privacy policy before the Meta app goes live.</p>
  <p>{{ config('app.name') }} answers the messages and comments people send to the Facebook pages connected to it. To do that it keeps
     the messages, the sender's name and Facebook page-scoped ID, and the page's access token (encrypted).</p>
  <p>The data is used only to answer and to show the conversation to the page's own team. It is not sold or shared with others.</p>
  <p>To ask for your data to be deleted, see <a href="{{ url('/data-deletion') }}">Data deletion</a>.</p>
@elseif ($kind === 'deletion')
  <h1>Data deletion</h1>
  <p class="note">Placeholder text: to be replaced with the final instructions before the Meta app goes live.</p>
  <p>To delete the data {{ config('app.name') }} keeps about you:</p>
  <ol>
    <li>On Facebook, go to Settings &amp; privacy &gt; Settings &gt; Apps and websites.</li>
    <li>Remove the app, and choose to send a deletion request.</li>
  </ol>
  <p>You get a confirmation code, and a page where you can check the request.</p>
@else
  <h1>Data deletion status</h1>
  <p>Confirmation code: <code>{{ $code }}</code></p>
  @if ($done)
    <p>This request was received and carried out on {{ \Illuminate\Support\Carbon::parse($done)->timezone('Asia/Manila')->format('M j, Y g:i A') }} (Manila time): the page access you gave was removed.</p>
  @else
    <p>No request with this code is known.</p>
  @endif
@endif
</body>
</html>
