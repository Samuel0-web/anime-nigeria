<?php
/** @var string $maintenanceMessage @var bool $maintenanceSignedIn @var string $maintenanceToken */
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Back soon | Anime Nigeria</title>
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#09090b">
    <link rel="icon" type="image/png" href="/uploads/logos/upscalemedia-transformed (1).png">
    <style<?= \App\Security\Nonce::attr() ?>>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px;
            background: #09090b; color: #f5f5f2;
            font-family: 'Atkinson Hyperlegible', system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif;
            line-height: 1.6;
        }
        .m-card {
            width: 100%; max-width: 30rem; padding: 2.5rem 2rem; text-align: center;
            background: #131317; border: 1px solid rgba(255, 255, 255, 0.1); border-radius: 22px;
        }
        .m-logo { height: 2.25rem; width: auto; margin-bottom: 1.75rem; }
        .m-icon {
            width: 3.5rem; height: 3.5rem; margin: 0 auto 1.25rem; display: grid; place-items: center;
            border-radius: 999px; background: rgba(223, 154, 27, 0.14); color: #DF9A1B;
        }
        h1 { margin: 0 0 0.75rem; font-size: 1.625rem; line-height: 1.2; }
        .m-message { margin: 0 0 1.5rem; color: #b3b3af; white-space: pre-line; overflow-wrap: anywhere; }
        .m-note { margin: 0; font-size: 0.8125rem; color: #6e6e6c; }
        .m-actions { margin-top: 1.5rem; }
        .m-btn {
            display: inline-block; padding: 0.6rem 1.25rem; border-radius: 999px; cursor: pointer;
            border: 1px solid rgba(255, 255, 255, 0.18); background: transparent; color: #f5f5f2;
            font: inherit; font-size: 0.875rem; font-weight: 600; text-decoration: none;
        }
        .m-btn:hover, .m-btn:focus-visible { background: rgba(255, 255, 255, 0.08); outline: none; }
        form { margin: 0; }
    </style>
</head>
<body>
    <main class="m-card" role="main">
        <img class="m-logo" src="/uploads/logos/Landscape-Anime-Nigeria-Logo.png" alt="Anime Nigeria">
        <div class="m-icon" aria-hidden="true">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.4-.6-.6-2.4z"/>
            </svg>
        </div>
        <h1>We&rsquo;ll be right back</h1>
        <p class="m-message"><?= $e($maintenanceMessage) ?></p>
        <p class="m-note">The member area is temporarily unavailable. The public site is still online.</p>

        <div class="m-actions">
            <?php if ($maintenanceSignedIn): ?>
                <form action="/logout" method="POST">
                    <input type="hidden" name="_token" value="<?= $e($maintenanceToken) ?>">
                    <button type="submit" class="m-btn">Sign out</button>
                </form>
            <?php else: ?>
                <a class="m-btn" href="/login">Sign in</a>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>