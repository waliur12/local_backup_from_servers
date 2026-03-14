<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $post->title }}</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 2rem; }
        .container { max-width: 800px; margin: auto; }
        .success { background: #e7f7ec; color: #155724; padding: .75rem; margin-bottom: 1rem; border-radius: 6px; }
        .actions a, .actions button { margin-right: .5rem; }
        form { display: inline; }
        article { border: 1px solid #ddd; border-radius: 8px; padding: 1rem; }
        .meta { color: #666; font-size: .9rem; margin-bottom: 1rem; }
    </style>
</head>
<body>
<div class="container">
    @if(session('success'))
        <div class="success">{{ session('success') }}</div>
    @endif

    <p><a href="{{ route('posts.index') }}">Back to list</a></p>

    <article>
        <h1>{{ $post->title }}</h1>
        <div class="meta">Created: {{ $post->created_at?->format('Y-m-d H:i') }}</div>
        <p>{!! nl2br(e($post->body)) !!}</p>
    </article>

    <div class="actions" style="margin-top: 1rem;">
        <a href="{{ route('posts.edit', $post) }}">Edit</a>
        <form action="{{ route('posts.destroy', $post) }}" method="POST">
            @csrf
            @method('DELETE')
            <button type="submit" onclick="return confirm('Delete this post?')">Delete</button>
        </form>
    </div>
</div>
</body>
</html>

