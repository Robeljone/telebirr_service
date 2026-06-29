<?php

declare(strict_types=1);

require __DIR__ . '/telebirr.php';

$title = $_POST['title'] ?? 'Test Order';
$amount = $_POST['amount'] ?? '100';
$error = null;
$checkoutUrl = null;
$orderResponse = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim((string) $title);
    $amount = trim((string) $amount);

    if ($title === '') {
        $error = 'Please enter an order title.';
    } elseif (!is_numeric($amount) || (float) $amount <= 0) {
        $error = 'Please enter a valid amount.';
    } else {
        try {
            $telebirr = new TelebirrService();
            $orderResponse = $telebirr->createOrder($title, $amount);
            $prepayId = findPrepayId($orderResponse);

            if (!$prepayId) {
                $error = 'Payment was created, but Telebirr did not return a prepay_id.';
            } else {
                $checkoutUrl = $telebirr->generateCheckoutUrl($prepayId);
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }
}

function findPrepayId(array $response): ?string
{
    $possiblePaths = [
        ['prepay_id'],
        ['prepayId'],
        ['data', 'prepay_id'],
        ['data', 'prepayId'],
        ['biz_content', 'prepay_id'],
        ['biz_content', 'prepayId'],
    ];

    foreach ($possiblePaths as $path) {
        $value = $response;

        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                continue 2;
            }

            $value = $value[$key];
        }

        if (is_scalar($value) && trim((string) $value) !== '') {
            return (string) $value;
        }
    }

    return null;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Telebirr Payment</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f6f7f9;
            --panel: #ffffff;
            --text: #17212b;
            --muted: #5e6b78;
            --border: #d9e0e7;
            --accent: #178f57;
            --accent-dark: #0e7143;
            --danger: #b3261e;
            --danger-bg: #fff1ef;
            --success-bg: #edf9f2;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: Arial, Helvetica, sans-serif;
            background: var(--bg);
            color: var(--text);
            display: grid;
            place-items: center;
            padding: 24px;
        }

        main {
            width: min(100%, 460px);
            background: var(--panel);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 28px;
            box-shadow: 0 18px 45px rgba(20, 33, 45, 0.08);
        }

        h1 {
            margin: 0 0 8px;
            font-size: 24px;
            line-height: 1.2;
        }

        p {
            margin: 0;
            color: var(--muted);
            line-height: 1.5;
        }

        form {
            display: grid;
            gap: 18px;
            margin-top: 24px;
        }

        label {
            display: grid;
            gap: 7px;
            font-size: 14px;
            font-weight: 700;
        }

        input {
            width: 100%;
            min-height: 46px;
            border: 1px solid var(--border);
            border-radius: 6px;
            padding: 10px 12px;
            font: inherit;
            color: var(--text);
            background: #fff;
        }

        input:focus {
            border-color: var(--accent);
            outline: 3px solid rgba(23, 143, 87, 0.18);
        }

        button,
        .checkout-link {
            min-height: 46px;
            border: 0;
            border-radius: 6px;
            padding: 12px 16px;
            background: var(--accent);
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            text-decoration: none;
        }

        button:hover,
        .checkout-link:hover {
            background: var(--accent-dark);
        }

        .message {
            margin-top: 18px;
            border-radius: 6px;
            padding: 13px 14px;
            line-height: 1.45;
            overflow-wrap: anywhere;
        }

        .error {
            color: var(--danger);
            background: var(--danger-bg);
            border: 1px solid #ffd2cd;
        }

        .success {
            display: grid;
            gap: 12px;
            background: var(--success-bg);
            border: 1px solid #c8efd7;
        }

        details {
            margin-top: 16px;
            color: var(--muted);
            font-size: 13px;
        }

        pre {
            max-height: 240px;
            overflow: auto;
            padding: 12px;
            background: #111820;
            border-radius: 6px;
            color: #e9eef3;
            font-size: 12px;
        }
    </style>
</head>
<body>
    <main>
        <h1>Telebirr Payment</h1>
        <p>Enter an order title and amount, then initialize the checkout payment.</p>
        <form method="post" action="">
            <label>
                Order title
                <input type="text" name="title" value="<?= e((string) $title) ?>" required>
            </label>

            <label>
                Amount ETB
                <input type="number" name="amount" value="<?= e((string) $amount) ?>" min="1" step="0.01" required>
            </label>

            <button type="submit">Initialize Payment</button>
        </form>

        <?php if ($error): ?>
            <div class="message error"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($checkoutUrl): ?>
            <div class="message success">
                <strong>Payment initialized.</strong>
                <a class="checkout-link" href="<?= e($checkoutUrl) ?>">Continue to Telebirr Checkout</a>
            </div>
        <?php endif; ?>

        <?php if ($orderResponse): ?>
            <details>
                <summary>Telebirr response</summary>
                <pre><?= e(json_encode($orderResponse, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '') ?></pre>
            </details>
        <?php endif; ?>
    </main>
</body>
</html>
