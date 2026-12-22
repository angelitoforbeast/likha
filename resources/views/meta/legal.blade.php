@php($app = config('app.name'))
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  {{-- Spec 454 amendment 1: the public pages of the server's Meta app (privacy policy, terms, data deletion instructions,
       a deletion request's status), adapted from the IncepxionBot app's pages. Shown only on a server with a Meta app. --}}
  <title>{{ ['privacy' => 'Privacy Policy', 'terms' => 'Terms of Service', 'deletion' => 'Data deletion', 'status' => 'Data deletion request'][$kind] }} · {{ $app }}</title>
  <style>
    :root { color-scheme: light; }
    body { margin:0; background:#fff; color:#1f2937; font:16px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
    main { max-width:46rem; margin:0 auto; padding:2rem 1rem 4rem; }
    .org { font-size:.8rem; letter-spacing:.08em; color:#4b5563; margin:0; }
    h1 { font-size:2rem; line-height:1.2; margin:.5rem 0 1rem; }
    h2 { font-size:1.25rem; margin:2.25rem 0 .5rem; }
    h3 { font-size:1.05rem; margin:1.5rem 0 .25rem; }
    nav { display:flex; flex-wrap:wrap; gap:.5rem 1rem; margin:1.5rem 0; }
    a { color:#1d4ed8; }
    code { font-size:.9em; background:#f3f4f6; padding:0 .2em; border-radius:3px; }
    footer { display:flex; flex-wrap:wrap; gap:.5rem 1.5rem; margin-top:3rem; padding-top:1rem; border-top:1px solid #e5e7eb; color:#4b5563; }
    dl { display:grid; grid-template-columns:max-content 1fr; gap:.25rem 1rem; }
    dt { font-weight:600; }
  </style>
</head>
<body>
<main id="top">
<p class="org">INCEPXION SERVICES INC.</p>
@if ($kind === 'privacy')
  <h1>Privacy Policy</h1>
  <p>How we handle your information when you use {{ $app }} or message a Facebook Page connected to our service.</p>
  <p>Effective and last updated: <time datetime="2026-12-22">December 22, 2026</time></p>
  <nav aria-label="Privacy policy sections">
    <a href="#information">Information we collect</a><a href="#use">How we use it</a><a href="#data-deletion">Data deletion</a><a href="#contact">Contact us</a>
  </nav>

  <h2 id="about">1. Who we are</h2>
  <p>{{ $app }} is operated by <strong>Incepxion Services Inc.</strong>, Philippines ("Incepxion," "we," "us"). It provides a
     customer conversation inbox, chatbot workflows, replies to Page comments and order taking for connected Facebook Pages.</p>
  <p>This policy covers information processed by this application, including during development and testing. It applies to
     the Page's team members and people who communicate with a connected Page. When a separate business operates that Page,
     it also determines how it uses the messages it receives; its own privacy notice applies to that business's activities.</p>

  <h2 id="information">2. Information we collect</h2>
  <ul>
    <li><strong>Messenger conversations:</strong> messages you send, Page and chatbot replies, timestamps, Facebook Page IDs,
        Page-scoped sender IDs, message IDs, delivery and read events, button or quick-reply responses, and attachment types
        and links supplied by Meta.</li>
    <li><strong>Page comments:</strong> comments posted on the connected Page's posts, the commenter's name and ID, and the
        public and private replies the Page sends to them.</li>
    <li><strong>Information you choose to share:</strong> your name, contact details, product questions, or other information
        included in your messages or answers to a chatbot.</li>
    <li><strong>Order details:</strong> the name, delivery address, phone number and items you give in chat to place an order,
        kept as the Page's order records.</li>
    <li><strong>Workspace records:</strong> conversation tags, internal notes, customer fields, chatbot steps, keywords, saved
        settings, and test conversations entered by the Page's team.</li>
    <li><strong>Team accounts:</strong> the name, email and role of each team member the Page's company adds, used to
        identify them and control access. Passwords are stored as salted password hashes. Each company and its Pages have
        separate access controls. Facebook sign-in is used only to connect Pages, not to sign in to {{ $app }}.</li>
    <li><strong>Page connection information:</strong> the Meta App ID, Page ID, connection and subscription status, the
        authorizing Facebook user ID, Page names and tasks returned during Facebook authorization, and the Page access tokens
        supplied through authorization. Page selection waits at most 10 minutes. Tokens and the app secret are stored
        encrypted on the server and are not returned to the browser.</li>
    <li><strong>Technical records:</strong> request times, message and recipient identifiers, API error details, and
        diagnostic reference IDs. The hosting provider may also process network, device, and security information necessary
        to operate the service.</li>
  </ul>
  <p>We receive this information from you, the connected Page, its authorized team members, Meta's Messenger and Page APIs,
     and the hosting service. We do not ask customers for Facebook passwords, payment card credentials, or government
     identification through the chatbot.</p>

  <h2 id="use">3. How and why we use information</h2>
  <p>We use information to:</p>
  <ul>
    <li>Display and organize conversations, respond to inquiries, and help the Page manage customer requests.</li>
    <li>Run configured chatbot workflows and retain information you provide during a conversation.</li>
    <li>Record the orders placed in chat so the Page's team can fulfil them.</li>
    <li>Connect an authorized Page, receive its messaging and comment events, and send replies through Messenger and on
        Page comments.</li>
    <li>Authenticate team members, protect the service, prevent duplicate messages, and diagnose delivery or connection
        problems.</li>
    <li>Handle privacy requests and meet applicable legal obligations.</li>
  </ul>
  <p>Depending on the activity, processing is based on steps you request before a transaction, performance of a service,
     legitimate interests in providing secure customer communications, legal obligations, or consent where required. Where we
     rely on consent, you may withdraw it by contacting us. This does not affect earlier lawful processing.</p>

  <h2 id="messenger">4. Facebook Page access</h2>
  <p>When a Page's manager connects a Page, {{ $app }} asks Meta for these permissions:</p>
  <ul>
    <li><code>pages_show_list</code>: to list the Pages the manager can connect.</li>
    <li><code>pages_messaging</code>: to receive and send the Page's Messenger messages.</li>
    <li><code>pages_manage_metadata</code>: to manage the Page's webhook subscriptions.</li>
    <li><code>pages_read_engagement</code>: to read the Page's posts and the comments on them.</li>
    <li><code>pages_manage_engagement</code>: to reply to comments on the Page's posts, publicly and with a private reply.</li>
    <li><code>business_management</code>: to reach Pages that belong to the manager's Meta business portfolio.</li>
  </ul>
  <p>Access is limited to the connected Page and the permissions authorized through Meta. Connecting a Page does not give us
     access to unrelated personal Messenger conversations.</p>
  <p>Page managers can manage the app's authorization in their Facebook or Meta business settings, or disconnect a Page in
     {{ $app }}. Disconnecting stops new messaging and comment replies in this app and removes that Page's saved access token;
     its history and other workspace data are kept. Removing authorization does not, by itself, erase conversation records
     already stored in {{ $app }}. To request removal of those records, use the
     <a href="#data-deletion">data deletion instructions below</a>.</p>

  <h2 id="automation">5. Chatbot replies</h2>
  <p>Replies may be written by a person or generated from rules and message templates configured by the Page's team. If the
     Page turns AI replies on, relevant customer messages, conversation context, configured instructions, and selected field
     values may be sent to the AI provider the Page picks (OpenAI, Anthropic or DeepSeek) to generate a response. Human
     takeover pauses automated replies. You can ask the Page for a person to review your question or correct information
     collected by the bot.</p>

  <h2 id="sharing">6. Who can receive information</h2>
  <p>The Page's company owner and assigned team members can access the conversations and records of that company.
     Information is also processed by providers needed to operate the service:</p>
  <ul>
    <li><strong>Meta:</strong> provides Facebook and Messenger, delivers the messages and comments exchanged with the
        connected Page. See the <a href="https://www.facebook.com/privacy/policy/" rel="noreferrer">Meta Privacy Policy</a>.</li>
    <li><strong>Amazon Web Services:</strong> hosts the application and its database in Singapore. See the
        <a href="https://aws.amazon.com/privacy/" rel="noreferrer">AWS Privacy Notice</a>.</li>
    <li><strong>AI providers, only when the Page turns AI replies on:</strong> OpenAI, Anthropic or DeepSeek, whichever the
        Page picks, process the requests sent to generate a reply. See the
        <a href="https://openai.com/policies/privacy-policy/" rel="noreferrer">OpenAI Privacy Policy</a>, the
        <a href="https://www.anthropic.com/legal/privacy" rel="noreferrer">Anthropic Privacy Policy</a> and the
        <a href="https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html" rel="noreferrer">DeepSeek Privacy Policy</a>.</li>
  </ul>
  <p>We may disclose information when required by law or when necessary to investigate abuse or protect legal rights and the
     security of the service. We do not sell Messenger conversation data or use it for unrelated advertising. This app does
     not use your Messenger content to train general-purpose AI models.</p>
  <p>Providers may process information outside the Philippines. Their handling of information is subject to the applicable
     service terms, privacy policies, and data protection obligations.</p>

  <h2 id="security">7. Security and browser technologies</h2>
  <p>The site uses HTTPS, authenticated team access, encrypted storage for Page tokens and the app secret, and signature
     verification for incoming Meta webhooks and callbacks. Saved tokens and the app secret are not returned to the browser,
     and application logs leave these credentials out. No system can guarantee absolute security.</p>
  <p>A one-time state value binds Facebook authorization to the session that started it. Essential sign-in cookies identify
     app sessions and are revoked on sign-out. {{ $app }} does not add advertising pixels or third-party marketing analytics
     to these pages. You can manage cookies in your browser; blocking essential cookies may affect sign-in.</p>

  <h2 id="retention">8. How long information is kept</h2>
  <p>Conversation and workspace records remain stored until removed. Retention is determined by the purpose of the
     conversation, ongoing customer support and orders, verified deletion requests, and any applicable legal requirements. The
     app does not currently apply an automatic age-based deletion schedule. Disconnecting a Page does not delete its
     records.</p>
  <p>Webhook deliveries from Meta are processed and then discarded; the resulting conversation records, message content, and
     identifiers remain in the workspace. Logs and any infrastructure backups are subject to the hosting provider's retention
     controls.</p>

  <h2 id="data-deletion">9. Your rights and data deletion</h2>
  <p>Subject to applicable law, you may request access to your personal information, correction, deletion or blocking, object
     to processing, withdraw consent, or request a portable copy. You may also raise a concern with the
     <a href="https://privacy.gov.ph/" rel="noreferrer">Philippine National Privacy Commission</a>. Read about these rights in
     the <a href="https://privacy.gov.ph/data-privacy-act/" rel="noreferrer">Philippine Data Privacy Act of 2012</a>.</p>
  @include('meta.legal-deletion', ['app' => $app])
  <p>These steps are also on the <a href="{{ url('/data-deletion') }}">Data deletion</a> page.</p>

  <h2 id="children">10. Children's information</h2>
  <p>{{ $app }} is a business communication tool and is not directed to children. We do not intentionally solicit children's
     personal information. If you believe a child has provided information that should be removed, contact us using the
     details below.</p>

  <h2 id="changes">11. Changes to this policy</h2>
  <p>We will update this page when our data handling changes and revise the date at the top. Where required, we will provide
     additional notice or obtain consent before a materially different use of your information.</p>

  <h2 id="contact">12. Contact us</h2>
  <p><strong>Incepxion Services Inc.</strong><br>Philippines</p>
  <p>Privacy and data requests: <a href="mailto:admin@incepxion.com">admin@incepxion.com</a></p>
  <p>You may also contact our <a href="https://www.facebook.com/IncepxionServicesInc" rel="noreferrer">official Facebook Page</a>
     and ask for help with a {{ $app }} privacy request.</p>
@elseif ($kind === 'terms')
  <h1>Terms of Service</h1>
  <p>The terms for using {{ $app }} to manage your Facebook Page conversations, comments and Messenger automations.</p>
  <p>Effective and last updated: <time datetime="2026-12-22">December 22, 2026</time></p>
  <nav aria-label="Terms of service sections">
    <a href="#accounts">Accounts and access</a><a href="#acceptable-use">Acceptable use</a><a href="#data">Your content and data</a><a href="#ending-access">Ending access</a><a href="#contact">Contact us</a>
  </nav>

  <h2 id="agreement">1. About these terms</h2>
  <p>{{ $app }} is operated by <strong>Incepxion Services Inc.</strong>, Philippines ("Incepxion," "we," or "us"). These Terms
     govern your use of our application and related services. By using the service as a team member of a company on it, you
     agree to these Terms. If you do not agree, do not use the service.</p>
  <p>You must be at least 18 years old and have the legal capacity to enter this agreement. If you act for a business or
     another organization, you confirm that you have authority to accept these Terms on its behalf.</p>
  <p>People who only message or comment on a connected Facebook Page are not required to become {{ $app }} users or accept
     these Terms. Our <a href="{{ url('/privacy') }}">Privacy Policy</a> explains our handling of their information. The Page
     operator's own terms and privacy notice also apply to its activities.</p>

  <h2 id="service">2. What the service provides</h2>
  <p>{{ $app }} provides a Messenger inbox, chatbot flows, keyword triggers, customer fields, replies to Page comments (public
     and private), order taking, and optional AI replies for connected Facebook Pages. Available functionality depends on your
     configuration, Page authorization, and the services needed to run it.</p>
  <p>You decide which flows and instructions to use and when to enable automation. Test your configuration before using it
     with customers and monitor conversations after changes.</p>

  <h2 id="accounts">3. Accounts, teams, and Page access</h2>
  <p>Provide accurate account information and connect only Pages you are authorized to manage. Keep your login credentials,
     API keys, and access tokens secure. Use individual team accounts and assign only the access each person needs. Notify us
     promptly if you suspect unauthorized access.</p>
  <p>Company owners are responsible for their authorized team members' use of the service and for removing access when it is
     no longer appropriate. You must not access another company's records, impersonate a Page owner, or share credentials to
     evade access restrictions.</p>
  <p>Connecting a Page authorizes us to process its messaging and comment events and send messages and comment replies
     according to your configuration and the permissions you grant. You can disconnect a Page in the application and revoke
     authorization through Meta. Do not provide your Facebook password to Incepxion or another team member.</p>

  <h2 id="messenger">4. Facebook and Messenger requirements</h2>
  <p>Your use of Facebook and Messenger must comply with Meta's applicable terms, messaging policies, permission requirements,
     and restrictions. Send messages only where permitted, respect customer requests to stop communications, and do not use
     automation to evade messaging windows, rate limits, or enforcement.</p>
  <p>Meta may change its APIs, permissions, availability, or your access. Incepxion cannot grant Meta permissions, guarantee app
     approval, or guarantee message delivery. {{ $app }} is an independent service and is not sponsored or endorsed by Meta.
     Facebook and Messenger names and trademarks belong to their respective owners.</p>

  <h2 id="acceptable-use">5. Acceptable use</h2>
  <p>You must not use the service to:</p>
  <ul>
    <li>Send spam, phishing messages, scams, deceptive offers, threats, or unlawful harassment.</li>
    <li>Distribute malware, infringe intellectual property, or promote unlawful products or activities.</li>
    <li>Collect or disclose personal information without a lawful basis or use customer data for an undisclosed purpose.</li>
    <li>Request passwords, payment card security codes, or other authentication secrets through a chatbot.</li>
    <li>Probe other accounts, bypass security or usage limits, interfere with the service, or misuse API credentials.</li>
    <li>Misrepresent an automated reply as an authorized human decision or make business claims you cannot substantiate.</li>
  </ul>
  <p>Do not use the service as an emergency service or as the sole basis for decisions requiring qualified medical, legal,
     financial, or other professional judgment.</p>

  <h2 id="ai">6. Automation and AI replies</h2>
  <p>AI replies are optional and depend on the provider the Page picks (OpenAI, Anthropic or DeepSeek), the model, and the
     credentials. When enabled, relevant messages, instructions, conversation context, and selected field values may be sent to
     that provider as described in our Privacy Policy.</p>
  <p>AI output can be inaccurate, incomplete, or inappropriate. Provide accurate business instructions, review your setup, and
     arrange human review for important questions. Do not rely on AI to invent prices, stock availability, guarantees,
     policies, or commitments. You remain responsible for the business information and communications you authorize.</p>
  <p>Use the available human takeover controls when a person needs to handle a conversation. Automation and AI availability are
     not guarantees of continuous support, sales results, or error-free responses.</p>

  <h2 id="data">7. Your content, privacy, and data</h2>
  <p>You retain your rights in the messages, instructions, images, flows, orders, and other content you provide. You grant
     Incepxion a limited right to store, process, transmit, and display that content as necessary to operate the service,
     follow your authorized instructions, protect the service, and meet legal obligations. This does not transfer ownership or
     authorize unrelated advertising use of Messenger content.</p>
  <p>You are responsible for having the necessary rights and lawful basis for the information you collect and process. Provide
     appropriate privacy notices, obtain consent where required, limit collection to what is necessary, and respect requests
     concerning personal information. Applicable requirements include the
     <a href="https://privacy.gov.ph/data-privacy-act/" rel="noreferrer">Philippine Data Privacy Act of 2012</a>.</p>
  <p>Our <a href="{{ url('/privacy') }}">Privacy Policy</a> explains processing, service providers, retention, and privacy
     requests. For access, correction, or deletion, follow the <a href="{{ url('/data-deletion') }}">data deletion
     instructions</a>. Disconnecting a Page or logging out does not automatically delete stored records.</p>

  <h2 id="third-parties">8. Third-party services and charges</h2>
  <p>The service is hosted on Amazon Web Services. Facebook, Messenger, AI providers, and other third-party services have their
     own terms and may impose separate charges or limits. You are responsible for charges incurred through the provider
     accounts and API keys you authorize, subject to your agreements with those providers.</p>
  <p>Any paid Incepxion plan, billing cycle, renewal, cancellation, or refund conditions must be disclosed and agreed separately
     before the related charge applies. These Terms do not establish an undisclosed fee, automatic renewal, or blanket
     no-refund policy, and do not override mandatory consumer rights or a separate purchase agreement.</p>
  <p>If you sell goods or services through a connected Page, you are responsible for your offers, transactions, fulfillment,
     customer support, and applicable refund obligations. Providing messaging software does not make Incepxion the seller in
     those transactions.</p>

  <h2 id="ownership">9. Incepxion's software and branding</h2>
  <p>Incepxion and its licensors retain their rights in the application, software, branding, and documentation. Subject to
     these Terms, you may use the service for your authorized business activities. You may not copy or resell the application,
     remove ownership notices, or use our branding in a way that falsely suggests endorsement. Rights provided by applicable
     law and separate open-source licenses remain unaffected.</p>

  <h2 id="availability">10. Availability and changes to the service</h2>
  <p>We may maintain, improve, or change the service. Interruptions can result from maintenance, faults, security incidents,
     expired credentials, or third-party outages. Unless separately agreed in writing, we do not promise a particular uptime,
     response time, backup schedule, or uninterrupted availability of a feature.</p>
  <p>Keep independent copies of important business records where you are authorized to do so. The service is not intended to
     be your only archive. We will provide reasonable notice of a material discontinuation where practicable, except where
     urgent security or legal reasons prevent it.</p>

  <h2 id="ending-access">11. Suspension and ending access</h2>
  <p>You may stop using the service and disconnect your Pages. To request account closure or removal of stored information,
     contact us using the details below and the Privacy Policy instructions. Stopping use does not itself cancel a separately
     agreed paid plan; follow its disclosed cancellation terms.</p>
  <p>We may restrict or suspend access where reasonably necessary to address a breach of these Terms, suspected unauthorized
     access, harm to others, a legal requirement, or a third-party restriction. Where practicable, we will explain the reason
     and provide an opportunity to resolve the issue. You may contact us to request review.</p>
  <p>After access ends, data is handled under our Privacy Policy and applicable law. We may retain records where legally
     required or necessary to resolve a dispute. These Terms do not waive anyone's statutory privacy rights.</p>

  <h2 id="liability">12. Disclaimers and responsibility</h2>
  <p>To the extent permitted by law, the service is provided as available, without a guarantee that it will meet every business
     requirement or that every automated message will be accurate or delivered. We are not responsible for losses caused
     solely by unauthorized changes you make, your misuse of the service, or third-party services outside our reasonable
     control.</p>
  <p>To the extent permitted by law, neither party is liable to the other for indirect or consequential losses arising from
     these Terms. This does not exclude responsibility for fraud, willful misconduct, gross negligence, or any obligation or
     liability that cannot lawfully be excluded. Mandatory consumer protections, privacy rights, and available statutory
     remedies remain in effect.</p>

  <h2 id="law-and-updates">13. Governing law, disputes, and updates</h2>
  <p>Philippine law governs these Terms, without limiting protections that must apply under another jurisdiction's laws. Please
     contact us first so we can try to resolve a concern. You retain the right to bring a complaint to a competent regulator or
     court; these Terms do not impose mandatory arbitration or waive that right.</p>
  <p>We may update these Terms and will revise the effective date on this page. For material changes, we will provide
     reasonable notice through the service or an available contact channel before they apply, unless an urgent legal or
     security change is needed. Changes will not retroactively remove accrued rights. If you do not agree to updated Terms,
     stop using the service and contact us about closing your account.</p>
  <p>If a provision is unenforceable, the remaining provisions continue to apply to the extent permitted by law. Any separate
     written agreement with Incepxion controls to the extent it expressly changes these Terms.</p>

  <h2 id="contact">14. Contact us</h2>
  <p><strong>Incepxion Services Inc.</strong><br>Philippines</p>
  <p>Terms, support, and account requests: <a href="mailto:admin@incepxion.com">admin@incepxion.com</a></p>
  <p>For personal information requests, see our <a href="{{ url('/data-deletion') }}">data deletion instructions</a>. Do not
     include passwords, API keys, or Page access tokens in a request.</p>
@elseif ($kind === 'deletion')
  <h1>Data deletion</h1>
  <p>How to have the data {{ $app }} keeps about you deleted.</p>
  <p>Effective and last updated: <time datetime="2026-12-22">December 22, 2026</time></p>
  <p>{{ $app }} keeps the messages and comments you send to a connected Facebook Page, the information you give in chat
     (such as order details), and the Page's connection details, on our hosting at Amazon Web Services. You can ask for them
     to be deleted in two ways.</p>
  @include('meta.legal-deletion', ['app' => $app])
  <p>Your rights under the <a href="https://privacy.gov.ph/data-privacy-act/" rel="noreferrer">Philippine Data Privacy Act of
     2012</a> and the rest of how we handle your information are in our <a href="{{ url('/privacy') }}">Privacy Policy</a>.</p>
  <h2 id="contact">Contact us</h2>
  <p><strong>Incepxion Services Inc.</strong><br>Philippines</p>
  <p>Privacy and data requests: <a href="mailto:admin@incepxion.com">admin@incepxion.com</a></p>
@else
  <h1>Data deletion request</h1>
  <p>{{ $app }} received this request from Facebook and it was carried out: the Page access that Facebook account gave
     {{ $app }} was removed.</p>
  <dl>
    <dt>Confirmation code</dt>
    <dd><code>{{ $code }}</code></dd>
    <dt>Status</dt>
    <dd>Completed {{ \Illuminate\Support\Carbon::parse($done)->timezone('Asia/Manila')->format('M j, Y g:i A') }} (Manila time)</dd>
  </dl>
  <p>To have other records deleted, see the <a href="{{ url('/data-deletion') }}">data deletion instructions</a>, or email
     <a href="mailto:admin@incepxion.com">admin@incepxion.com</a>.</p>
@endif
<footer>
  <span>© 2026 Incepxion Services Inc.</span>
  <a href="{{ url('/privacy') }}">Privacy Policy</a>
  <a href="{{ url('/terms') }}">Terms of Service</a>
  <a href="{{ url('/data-deletion') }}">Data deletion</a>
  <a href="#top">Back to top</a>
</footer>
</main>
</body>
</html>
