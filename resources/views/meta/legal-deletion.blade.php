{{-- Spec 454 amendment 1: the data deletion part, shared by the privacy policy (section 9) and /data-deletion. --}}
<h3>Facebook data deletion callback</h3>
<p>When you remove {{ $app }} in your Facebook settings and send a deletion request, Meta sends us a verified request.
   We then remove the Page access tokens that Facebook account gave {{ $app }} and mark those Pages as needing a new
   connection, and Facebook shows you a confirmation code and a status link where you can check the request.</p>
<ol>
  <li>On Facebook, go to Settings &amp; privacy &gt; Settings &gt; Apps and websites (or Business integrations).</li>
  <li>Remove {{ $app }}, and choose to send a deletion request.</li>
  <li>Keep the confirmation code. The status link shows when the request was carried out.</li>
</ol>
<p>Shared business Page records are separate. Removing one manager's Facebook authorization does not delete other users'
   conversations, orders, templates or team accounts. Affected Page connections need fresh manager authorization. Follow
   the instructions below to request deletion of other personal information.</p>
<p>We keep the confirmation code and the time the request was carried out, so the status link keeps working. The code does
   not contain your Facebook ID.</p>

<h3>Request access, correction, or deletion</h3>
<ol>
  <li>Email <a href="mailto:admin@incepxion.com?subject={{ rawurlencode($app . ' — Data deletion') }}">admin@incepxion.com</a>
      with the subject <strong>{{ $app }} — Data deletion</strong>, or describe the other privacy request you want to make.</li>
  <li>Include the Facebook Page name or link, the profile name used to message it, and an approximate conversation date.
      Team members should also give their company and sign-in email.</li>
  <li>Tell us which records you want accessed, corrected, or deleted. We may ask you to confirm the request from the same
      Messenger account to protect other people's information.</li>
</ol>
<p>Do not send passwords, Page access tokens, or app secrets. We review requests and remove applicable records, including
   those on our hosting at Amazon Web Services, after verification, unless retention is legally required. If part of a
   request cannot be fulfilled, we will explain the reason and respond through the contact channel you provided.</p>
<p>Deletion from {{ $app }} does not delete copies held by Meta or a separate business in its own systems. Contact those
   providers separately about records they control.</p>
