<!DOCTYPE html>
<html>

<head>
    <title>Google Drive Authentication</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 600px;
            margin: 50px auto;
            padding: 20px;
            background: #f5f5f5;
        }

        .success {
            background: #4CAF50;
            color: white;
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .info {
            background: white;
            padding: 15px;
            border-radius: 5px;
            border-left: 4px solid #2196F3;
        }

        .warning {
            background: #fff3cd;
            padding: 15px;
            border-radius: 5px;
            border-left: 4px solid #ffc107;
            margin-top: 20px;
        }

        code {
            background: #f4f4f4;
            padding: 2px 6px;
            border-radius: 3px;
            font-family: monospace;
        }

        ul {
            margin: 10px 0;
        }
    </style>
</head>

<body>
    <div class="success">
        <h2>✅ Authentication Successful!</h2>
        <p>Google Drive token has been saved successfully.</p>
    </div>

    <div class="info">
        <h3>Token Information:</h3>
        <ul>
            <li><strong>Token Path:</strong> <code>{{ $tokenPath }}</code></li>
            <li><strong>Has Refresh Token:</strong> {{ $hasRefreshToken ? '✅ Yes' : '❌ No' }}</li>
            <li><strong>Expires In:</strong> {{ $expiresIn }} seconds</li>
            <li><strong>Token Preview:</strong> <code>{{ $tokenPreview }}</code></li>
        </ul>
    </div>

    @if(!$hasRefreshToken)
    <div class="warning">
        <h3>⚠️ Warning: No Refresh Token</h3>
        <p>Your token doesn't include a refresh token, which means it will expire and you'll need to re-authenticate.
        </p>
        <p><strong>To fix this:</strong></p>
        <ol>
            <li>Go to <a href="https://myaccount.google.com/permissions" target="_blank">Google Account Permissions</a>
            </li>
            <li>Remove access for your application</li>
            <li>Re-authenticate by visiting <a href="/google/auth">/google/auth</a> again</li>
        </ol>
    </div>
    @endif

    <div class="info" style="margin-top: 20px;">
        <h3>Next Steps:</h3>
        <p>Now you can run the upload command:</p>
        <code>php artisan gdrive:upload --limit=10</code>
    </div>

    <div class="info" style="margin-top: 20px;">
        <p><a href="/google/test">🔍 Test Token Status</a></p>
    </div>
</body>

</html>
