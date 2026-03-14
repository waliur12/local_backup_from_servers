<!DOCTYPE html>
<html>

<head>
    <title>Google Drive Files Browser</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Arial, sans-serif;
            background: #f5f5f5;
            padding: 20px;
        }

        .container {
            max-width: 1400px;
            margin: 0 auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .header {
            padding: 20px;
            border-bottom: 1px solid #e0e0e0;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 8px 8px 0 0;
        }

        h1 {
            font-size: 24px;
            margin-bottom: 10px;
        }

        .stats {
            display: flex;
            gap: 20px;
            margin-top: 10px;
            font-size: 14px;
            opacity: 0.9;
        }

        .search-bar {
            padding: 20px;
            border-bottom: 1px solid #e0e0e0;
        }

        .search-bar input {
            width: 100%;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-size: 14px;
        }

        .file-list {
            padding: 20px;
        }

        .file-item {
            display: flex;
            align-items: center;
            padding: 15px;
            border-bottom: 1px solid #f0f0f0;
            transition: background 0.2s;
        }

        .file-item:hover {
            background: #f9f9f9;
        }

        .file-info {
            flex: 1;
            min-width: 0;
        }

        .file-name {
            font-weight: 500;
            color: #333;
            margin-bottom: 5px;
            word-break: break-all;
        }

        .file-meta {
            font-size: 12px;
            color: #666;
        }

        .file-actions {
            display: flex;
            gap: 10px;
        }

        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            font-size: 14px;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: #667eea;
            color: white;
        }

        .btn-primary:hover {
            background: #5568d3;
        }

        .btn-secondary {
            background: #e0e0e0;
            color: #333;
        }

        .btn-secondary:hover {
            background: #d0d0d0;
        }

        .pagination {
            padding: 20px;
            text-align: center;
            border-top: 1px solid #e0e0e0;
        }

        .pagination a,
        .pagination span {
            padding: 8px 12px;
            margin: 0 2px;
            text-decoration: none;
            color: #667eea;
            border-radius: 4px;
        }

        .pagination .active {
            background: #667eea;
            color: white;
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #999;
        }

        .file-size {
            display: inline-block;
            padding: 2px 8px;
            background: #e3f2fd;
            color: #1976d2;
            border-radius: 3px;
            font-size: 11px;
            margin-left: 10px;
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="header">
            <h1>📁 Google Drive Files Browser</h1>
            <div class="stats">
                <span>📊 Total Files: {{ number_format($files->total()) }}</span>
                <span>💾 Total Size: {{ number_format(App\Models\GdriveUpload::where('is_uploaded',
                    true)->sum('encrypted_size') / 1024 / 1024 / 1024, 2) }} GB</span>
            </div>
        </div>

        <div class="search-bar">
            <form method="GET" action="/gdrive/browse">
                <input type="text" name="search" placeholder="🔍 Search by filename or path..." value="{{ $search }}">
            </form>
        </div>

        <div class="file-list">
            @forelse($files as $file)
            <div class="file-item">
                <div class="file-info">
                    <div class="file-name">
                        📄 {{ basename($file->local_path) }}
                        <span class="file-size">
                            {{ number_format($file->encrypted_size / 1024 / 1024, 2) }} MB
                        </span>
                    </div>
                    <div class="file-meta">
                        <strong>Path:</strong> {{ $file->gdrive_path }}<br>
                        <strong>Uploaded:</strong> {{ $file->uploaded_at->diffForHumans() }}
                        ({{ $file->uploaded_at->format('Y-m-d H:i') }})
                    </div>
                </div>
                <div class="file-actions">
                    <a href="/gdrive/download/{{ $file->id }}" class="btn btn-primary">
                        ⬇️ Download & Decrypt
                    </a>
                    <a href="/gdrive/download-encrypted/{{ $file->id }}" class="btn btn-secondary">
                        🔒 Download Encrypted
                    </a>
                </div>
            </div>
            @empty
            <div class="empty-state">
                <h3>No files found</h3>
                <p>{{ $search ? 'Try a different search term' : 'No files have been uploaded yet' }}</p>
            </div>
            @endforelse
        </div>

        @if($files->hasPages())
        <div class="pagination">
            {{ $files->appends(['search' => $search])->links('pagination::simple-bootstrap-4') }}
        </div>
        @endif
    </div>
</body>

</html>