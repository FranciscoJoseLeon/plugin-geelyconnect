<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Geely Connect — Verification</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background: #1a1d23;
            color: #e2e8f0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 20px;
        }
        .card {
            background: #2d3748;
            border-radius: 12px;
            padding: 28px 32px;
            max-width: 420px;
            width: 100%;
            text-align: center;
            box-shadow: 0 4px 24px rgba(0,0,0,0.4);
        }
        .card h2 {
            font-size: 18px;
            margin-bottom: 6px;
            color: #63b3ed;
        }
        .card p {
            font-size: 13px;
            color: #a0aec0;
            margin-bottom: 16px;
        }
        #captcha_container {
            min-height: 80px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .spinner {
            border: 3px solid #4a5568;
            border-top: 3px solid #63b3ed;
            border-radius: 50%;
            width: 32px;
            height: 32px;
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        .status { margin-top: 14px; font-size: 13px; }
        .status.ok { color: #68d391; }
        .status.err { color: #fc8181; }
        .close-hint { margin-top: 12px; font-size: 12px; color: #718096; }
    </style>
</head>
<body>
    <div class="card">
        <h2>🔒 Geely Connect — Human Verification</h2>
        <p>Solve the puzzle below. This window will close automatically.</p>
        <div id="captcha_container"><div class="spinner"></div></div>
        <div id="status_msg" class="status"></div>
        <div class="close-hint" id="close_hint" style="display:none;">You can close this window now.</div>
    </div>

    <script src="https://static.geetest.com/v4/gt4.js"></script>
    <script>
    (function () {
        var params = new URLSearchParams(window.location.search);
        var captchaId = params.get('captcha_id') || '72e093910935347a885852f80967f6b4';
        var container = document.getElementById('captcha_container');
        var statusMsg = document.getElementById('status_msg');
        var closeHint = document.getElementById('close_hint');

        function showError(msg) {
            container.innerHTML = '';
            statusMsg.className = 'status err';
            statusMsg.textContent = msg;
        }

        function sendResult(data) {
            if (window.opener && !window.opener.closed) {
                window.opener.postMessage({type: 'geelyconnect_captcha_result', data: data}, '*');
                statusMsg.className = 'status ok';
                statusMsg.textContent = '✓ Verification complete! Sending OTP...';
                closeHint.style.display = 'block';
                setTimeout(function () { window.close(); }, 1500);
            } else {
                showError('Parent window was closed. Please try again from the plugin configuration.');
            }
        }

        if (typeof initGeetest4 !== 'function') {
            showError('Failed to load GeeTest library. Check your network connection.');
            return;
        }

        initGeetest4({
            captchaId: captchaId,
            product: 'bind',
            language: 'en'
        }, function (captchaObj) {
            captchaObj.onReady(function () {
                container.innerHTML = '';
                captchaObj.showCaptcha();
            });
            captchaObj.onSuccess(function () {
                var validate = captchaObj.getValidate();
                sendResult(validate);
            });
            captchaObj.onError(function (err) {
                showError('GeeTest error: ' + (err && err.error_code ? err.error_code : 'unknown'));
            });
            captchaObj.onClose(function () {
                statusMsg.className = 'status';
                statusMsg.textContent = 'Challenge dismissed. Reload this page to try again.';
            });
        });
    })();
    </script>
</body>
</html>
