<?php

namespace App\Http\Controllers\Site;

use App\Enums\PostCategory;
use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(Request $request): View
    {
        $category = PostCategory::tryFrom((string) $request->query('category', ''));

        $posts = Post::query()
            ->published()
            ->when($category, fn ($query) => $query->where('category', $category->value))
            ->latest('published_at')
            ->latest('id')
            ->paginate(9)
            ->withQueryString();

        return view('site.posts.index', [
            'posts' => $posts,
            'category' => $category,
        ]);
    }

    public function show(Post $post): View
    {
        abort_unless($post->isLive(), 404);

        $post->load(['author:id,name', 'event' => fn ($query) => $query->published()]);

        $related = Post::query()
            ->published()
            ->whereKeyNot($post->getKey())
            ->where('category', $post->category->value)
            ->latest('published_at')
            ->limit(3)
            ->get();

        return view('site.posts.show', [
            'post' => $post,
            'related' => $related,
        ]);
    }
}
