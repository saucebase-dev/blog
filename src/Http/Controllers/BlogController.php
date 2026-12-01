<?php

namespace Modules\Blog\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Blog\Data\CategoryData;
use Modules\Blog\Data\PostData;
use Modules\Blog\Models\Category;
use Modules\Blog\Models\Post;
use Modules\Blog\Models\Redirect;
use Modules\Blog\Models\Tag;
use Saucebase\Core\Settings\GeneralSettings;
use Spatie\Feed\Feed;

class BlogController
{
    public function index(): Response
    {
        return $this->listing(Post::published());
    }

    public function category(Category $category): Response
    {
        abort_unless($category->isPubliclyVisible(), 404);

        return $this->listing(Post::published()->whereBelongsTo($category), [
            'title' => $category->name,
            'description' => __('Posts filed under :name.', ['name' => $category->name]),
        ], $category);
    }

    public function tag(Tag $tag): Response
    {
        abort_unless($tag->isPubliclyVisible(), 404);

        return $this->listing(Post::published()->whereRelation('tags', 'blog_tags.id', $tag->id), [
            'title' => '#'.$tag->name,
            'description' => __('Posts tagged :name.', ['name' => $tag->name]),
        ]);
    }

    /**
     * One listing page for the whole blog, a category and a tag, so the three
     * cannot drift apart.
     *
     * @param  Builder<Post>  $posts
     * @param  array{title: string, description: string}|null  $heading  null on the blog index, which the page titles itself
     * @param  Category|null  $activeCategory  the category being listed, highlighted in the category menu
     */
    private function listing(Builder $posts, ?array $heading = null, ?Category $activeCategory = null): Response
    {
        $posts = $posts
            ->with(['category', 'tags', 'author', 'media'])
            ->orderByDesc('published_at')
            ->paginate(12);

        return Inertia::render('Blog::Index', [
            'posts' => $posts->through(fn (Post $post) => PostData::fromPost($post)),
            'heading' => $heading,
            // Only categories with something to read, the same rule the sitemap uses.
            'categories' => Category::withPublishedPosts()
                ->orderBy('name')
                ->get()
                ->map(fn (Category $category) => CategoryData::from($category)),
            'activeCategory' => $activeCategory?->slug,
        ])->withSSR();
    }

    /**
     * The RSS feed of published posts.
     *
     * Built here rather than through the package's `feed.feeds` config and route
     * macro: the module owns its route, and the app publishes no feed config.
     */
    public function feed(GeneralSettings $settings): Feed
    {
        $posts = Post::published()
            ->with(['category', 'author', 'media'])
            ->orderByDesc('published_at')
            ->limit(50)
            ->get();

        return new Feed(
            title: $settings->site_name,
            items: $posts,
            url: route('blog.feed'),
            view: 'feed::rss',
            description: $settings->site_description ?? $settings->site_tagline ?? __('Blog'),
            language: app()->getLocale(),
            format: 'rss',
        );
    }

    /**
     * Any post, published or not, on its real page, for whoever can edit it.
     *
     * A 404 for everyone else rather than a 403, so the link does not even
     * confirm that the draft exists.
     */
    public function preview(Request $request, Post $post): Response
    {
        abort_unless($request->user()?->can('manage blog'), 404);

        return $this->render($post->load(['category', 'tags', 'author', 'media']), preview: true);
    }

    public function show(Request $request, string $categoryOrSlug, ?string $slug = null): Response|RedirectResponse
    {
        $query = Post::published()->with(['category', 'tags', 'author', 'media']);

        $post = $slug !== null
            ? $query->whereRelation('category', 'slug', $categoryOrSlug)->where('slug', $slug)->first()
            : $query->where('slug', $categoryOrSlug)->first();

        if ($post === null) {
            return Redirect::responseFor($request);
        }

        return $this->render($post);
    }

    /**
     * @param  bool  $preview  shown to an admin before the post is public: marked as such and kept out of search
     */
    private function render(Post $post, bool $preview = false): Response
    {
        $related = $post->relatedPosts()
            ->with(['category', 'tags', 'author', 'media'])
            ->limit(3)
            ->get()
            ->map(fn (Post $p) => PostData::fromPost($p));

        $data = PostData::fromPost($post, content: $post->content);

        return Inertia::render('Blog::Show', [
            'post' => $data,
            'related' => $related,
            'preview' => $preview,
            'json_ld' => $this->jsonLd($post, $data),
        ])->withSSR();
    }

    /**
     * The Article and BreadcrumbList blocks, ready to print. Built here once for both
     * stacks: JSON_HEX_TAG escapes `<` and `>`, so a title holding `</script>` cannot
     * end the script tag the page prints them in.
     *
     * @return list<string>
     */
    private function jsonLd(Post $post, PostData $data): array
    {
        $article = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $data->title,
            'description' => $data->excerpt,
            'image' => $data->cover_url ?: null,
            'datePublished' => $data->published_at,
            'dateModified' => $data->updated_at,
            'author' => $post->author ? ['@type' => 'Person', 'name' => $post->author->name] : null,
            'url' => $data->url,
        ], fn ($value) => $value !== null);

        // The same trail as the visible breadcrumbs, which search results can show in place of the URL.
        $crumbs = [
            ['name' => __('Blog'), 'item' => route('blog.index')],
            ...($post->category ? [['name' => $post->category->name, 'item' => route('blog.category', $post->category->slug)]] : []),
            ['name' => $data->title, 'item' => $data->url],
        ];

        $breadcrumbs = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(
                fn (array $crumb, int $index) => ['@type' => 'ListItem', 'position' => $index + 1, ...$crumb],
                $crumbs,
                array_keys($crumbs),
            ),
        ];

        $flags = JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

        return [json_encode($article, $flags), json_encode($breadcrumbs, $flags)];
    }
}
