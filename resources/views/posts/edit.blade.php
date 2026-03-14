<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Post</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 2rem; }
        .container { max-width: 700px; margin: auto; }
        .error { color: #b42318; margin-top: .25rem; }
        .field { margin-bottom: 1rem; }
        input, textarea { width: 100%; padding: .65rem; border: 1px solid #ccc; border-radius: 6px; }
        button { padding: .6rem 1rem; }
    </style>
</head>
<body>
<div class="container">
    <h1>Edit Post</h1>
    <p><a href="{{ route('posts.show', $post) }}">Back to post</a></p>

    <form action="{{ route('posts.update', $post) }}" method="POST">
        @csrf
        @method('PUT')

        <div class="field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" value="{{ old('title', $post->title) }}" required>
            @error('title') <div class="error">{{ $message }}</div> @enderror
        </div>

        <div class="field">
            <label for="body">Body</label>
            <textarea id="body" name="body" rows="8" required>{{ old('body', $post->body) }}</textarea>
            @error('body') <div class="error">{{ $message }}</div> @enderror
        </div>

        <button type="submit">Update</button>
    </form>
</div>
</body>
</html>

