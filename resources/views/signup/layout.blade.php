{{-- Spec 414: the frame of the sign-up pages (no account yet, so no site layout). No outside files: works offline. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title')</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: linear-gradient(135deg, #f3f4f6, #dbeafe); color: #111827; display: flex; align-items: flex-start; justify-content: center; padding: 40px 16px; }
        .card { background: #fff; width: 100%; max-width: 560px; border-radius: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .10); padding: 28px; }
        h1 { margin: 0 0 4px; font-size: 24px; color: #1d4ed8; }
        .sub { margin: 0 0 20px; color: #4b5563; font-size: 14px; }
        label { display: block; font-size: 13px; font-weight: 600; margin: 14px 0 4px; color: #1f2937; }
        .hint { font-weight: 400; color: #6b7280; }
        input[type=text], select, textarea { width: 100%; border: 1px solid #d1d5db; border-radius: 6px; padding: 9px 10px; font: inherit; font-size: 14px; background: #fff; }
        textarea { min-height: 84px; resize: vertical; }
        input[type=file] { font-size: 13px; }
        .row { display: flex; gap: 12px; } .row > div { flex: 1; min-width: 0; }
        .btn { display: inline-block; border: 0; border-radius: 6px; padding: 10px 16px; font-weight: 600; font-size: 14px; cursor: pointer; text-decoration: none; }
        .btn-primary { background: #2563eb; color: #fff; width: 100%; margin-top: 20px; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-light { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
        .errors { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; border-radius: 6px; padding: 10px 12px; font-size: 13px; margin-bottom: 12px; }
        .errors ul { margin: 0; padding-left: 18px; }
        .field-error { color: #b91c1c; font-size: 12px; margin-top: 3px; }
        .facts { width: 100%; border-collapse: collapse; font-size: 14px; margin: 8px 0 16px; }
        .facts th { text-align: left; color: #6b7280; font-weight: 500; padding: 7px 10px 7px 0; width: 38%; vertical-align: top; }
        .facts td { padding: 7px 0; overflow-wrap: anywhere; white-space: pre-line; }
        .facts tr + tr th, .facts tr + tr td { border-top: 1px solid #f1f5f9; }
        .pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .pill-wait { background: #fef3c7; color: #92400e; } .pill-no { background: #fee2e2; color: #991b1b; } .pill-ok { background: #dcfce7; color: #166534; }
        .reason { background: #fff7ed; border: 1px solid #fed7aa; border-radius: 6px; padding: 10px 12px; white-space: pre-line; overflow-wrap: anywhere; font-size: 14px; }
        .logo { width: 72px; height: 72px; object-fit: contain; border: 1px solid #e5e7eb; border-radius: 8px; background: #fff; }
        .muted { color: #6b7280; font-size: 13px; }
        @media (max-width: 480px) { body { padding: 16px 10px; } .card { padding: 20px 16px; } .row { flex-direction: column; gap: 0; } }
    </style>
</head>
<body>
<main class="card">
    @yield('body')
</main>
</body>
</html>
