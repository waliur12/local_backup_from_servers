<?php

namespace Tests\Feature;

use App\Models\Post;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostCrudTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('posts');
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->timestamps();
        });
    }

    public function test_posts_index_displays_created_posts(): void
    {
        Post::query()->create([
            'title' => 'First Post',
            'body' => 'First body',
        ]);

        Post::query()->create([
            'title' => 'Second Post',
            'body' => 'Second body',
        ]);

        $response = $this->get(route('posts.index'));

        $response->assertOk();
        $response->assertSee('First Post');
        $response->assertSee('Second Post');
    }

    public function test_can_store_a_post(): void
    {
        $response = $this->post(route('posts.store'), [
            'title' => 'New Post',
            'body' => 'This is a new post body.',
        ]);

        $post = Post::query()->first();

        $this->assertNotNull($post);
        $this->assertDatabaseHas('posts', [
            'title' => 'New Post',
            'body' => 'This is a new post body.',
        ]);
        $response->assertRedirect(route('posts.show', $post));
    }

    public function test_store_requires_title_and_body(): void
    {
        $response = $this->from(route('posts.create'))
            ->post(route('posts.store'), [
                'title' => '',
                'body' => '',
            ]);

        $response->assertRedirect(route('posts.create'));
        $response->assertSessionHasErrors(['title', 'body']);
        $this->assertDatabaseCount('posts', 0);
    }

    public function test_can_show_a_single_post(): void
    {
        $post = Post::query()->create([
            'title' => 'Show Post',
            'body' => 'Show post body',
        ]);

        $response = $this->get(route('posts.show', $post));

        $response->assertOk();
        $response->assertSee('Show Post');
        $response->assertSee('Show post body');
    }

    public function test_can_update_a_post(): void
    {
        $post = Post::query()->create([
            'title' => 'Old Title',
            'body' => 'Old body',
        ]);

        $response = $this->put(route('posts.update', $post), [
            'title' => 'Updated Title',
            'body' => 'Updated body',
        ]);

        $response->assertRedirect(route('posts.show', $post));
        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'title' => 'Updated Title',
            'body' => 'Updated body',
        ]);
    }

    public function test_update_requires_title_and_body(): void
    {
        $post = Post::query()->create([
            'title' => 'Old Title',
            'body' => 'Old body',
        ]);

        $response = $this->from(route('posts.edit', $post))
            ->put(route('posts.update', $post), [
                'title' => '',
                'body' => '',
            ]);

        $response->assertRedirect(route('posts.edit', $post));
        $response->assertSessionHasErrors(['title', 'body']);
    }

    public function test_can_delete_a_post(): void
    {
        $post = Post::query()->create([
            'title' => 'Delete Me',
            'body' => 'To be deleted',
        ]);

        $response = $this->delete(route('posts.destroy', $post));

        $response->assertRedirect(route('posts.index'));
        $this->assertDatabaseMissing('posts', ['id' => $post->id]);
    }
}

