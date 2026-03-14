<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Posts</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 2rem; }
        .container { max-width: 900px; margin: auto; }
        .actions a, .actions button { margin-right: .5rem; }
        .card { border: 1px solid #ddd; border-radius: 8px; padding: 1rem; margin-bottom: 1rem; }
        .success { background: #e7f7ec; color: #155724; padding: .75rem; margin-bottom: 1rem; border-radius: 6px; }
        form { display: inline; }
    </style>
</head>
<body>
<div class="container">
    <h1>Posts</h1>

    @if(session('success'))
        <div class="success">{{ session('success') }}</div>
    @endif

    <p><a href="{{ route('posts.create') }}">Create New Post</a></p>

    @forelse($posts as $post)
        <div class="card">
            <h3>{{ $post->title }}</h3>
            <p>{{ \Illuminate\Support\Str::limit($post->body, 160) }}</p>
            <div class="actions">
                <a href="{{ route('posts.show', $post) }}">View</a>
                <a href="{{ route('posts.edit', $post) }}">Edit</a>
                <form action="{{ route('posts.destroy', $post) }}" method="POST">
                    @csrf
                    @method('DELETE')
                    <button type="submit" onclick="return confirm('Delete this post?')">Delete</button>
                </form>
            </div>
        </div>
    @empty
        <p>No posts found.</p>
    @endforelse

    {{ $posts->links() }}
</div>
</body>
</html>

