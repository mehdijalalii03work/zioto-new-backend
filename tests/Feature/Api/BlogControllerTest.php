<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Blog\Models\BlogPost;
use Tests\TestCase;

class BlogControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_blog_posts_are_ordered_by_highest_sort_order_first(): void
    {
        BlogPost::factory()->published()->create([
            'title' => 'Older article',
            'slug' => 'older-article',
            'sort_order' => 1,
            'published_at' => now()->subDay(),
        ]);
        BlogPost::factory()->published()->create([
            'title' => 'Newer article',
            'slug' => 'newer-article',
            'sort_order' => 10,
            'published_at' => now(),
        ]);

        $this->getJson('/api/blog/posts')
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'newer-article')
            ->assertJsonPath('data.1.slug', 'older-article');
    }

    public function test_post_detail_loads_with_responsive_media_without_named_conversions(): void
    {
        Storage::fake('public');
        $post = BlogPost::factory()->published()->create([
            'slug' => 'responsive-image-article',
        ]);
        $post->addMedia(UploadedFile::fake()->image('featured.jpg', 1200, 800))
            ->toMediaCollection('featured-image');

        $this->getJson('/api/blog/posts/'.$post->slug)
            ->assertOk()
            ->assertJsonPath('data.slug', 'responsive-image-article')
            ->assertJsonPath('data.image_responsive.original', $post->getFirstMedia('featured-image')->getUrl());
    }
}
