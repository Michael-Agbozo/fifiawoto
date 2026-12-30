<?php

use App\Enums\PostCategory;
use App\Enums\PostStatus;
use App\Models\Event;
use App\Models\Post;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component
{
    use WithFileUploads;
    use WithPagination;

    /** Fields whose before/after values are safe to copy into the audit log. */
    private const AUDITED_VALUES = ['title', 'slug', 'category', 'status', 'published_at', 'event_id'];

    #[Locked]
    public ?int $editingId = null;

    public string $title = '';

    public string $excerpt = '';

    public string $body = '';

    public string $category = 'news';

    public string $status = 'draft';

    public string $published_at = '';

    public ?int $event_id = null;

    #[Locked]
    public string $cover_image_path = '';

    public $cover_image_upload = null;

    public bool $remove_cover_image = false;

    public bool $showForm = false;

    public ?int $confirmDeleteId = null;

    public ?string $flashMessage = null;

    public string $search = '';

    public string $statusFilter = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'view'), 403);
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'body' => ['required', 'string', 'max:50000'],
            'category' => ['required', Rule::enum(PostCategory::class)],
            'status' => ['required', Rule::enum(PostStatus::class)],
            'published_at' => ['nullable', 'date'],
            'event_id' => ['nullable', 'integer', Rule::exists('events', 'id')],
            'cover_image_upload' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    public function startCreate(): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'create'), 403);

        $this->resetForm();
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'update'), 403);

        $post = Post::query()->findOrFail($id);
        $this->resetForm();
        $this->editingId = $post->id;
        $this->title = $post->title;
        $this->excerpt = (string) $post->excerpt;
        $this->body = $post->body;
        $this->category = $post->category->value;
        $this->status = $post->status->value;
        $this->published_at = $post->published_at?->format('Y-m-d\TH:i') ?? '';
        $this->event_id = $post->event_id;
        $this->cover_image_path = (string) $post->cover_image_path;
        $this->showForm = true;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->canDo('posts', $this->editingId ? 'update' : 'create'), 403);

        $data = $this->validate();

        $existing = $this->editingId ? Post::query()->findOrFail($this->editingId) : null;

        // The stored file always comes from the record, never from client state.
        $oldCoverPath = $existing?->cover_image_path ?: null;
        $coverPath = $this->remove_cover_image ? null : $oldCoverPath;

        if ($this->cover_image_upload) {
            $coverPath = $this->cover_image_upload->store('posts', 'public');
        }

        $isPublished = $data['status'] === PostStatus::Published->value;

        $payload = [
            'title' => $data['title'],
            'excerpt' => filled($data['excerpt']) ? $data['excerpt'] : null,
            'body' => $data['body'],
            'category' => $data['category'],
            'status' => $data['status'],
            // A blank date publishes now; a future date schedules it.
            'published_at' => $isPublished
                ? (filled($data['published_at']) ? Carbon::parse($data['published_at']) : ($existing?->published_at ?? now()))
                : (filled($data['published_at']) ? Carbon::parse($data['published_at']) : null),
            'event_id' => $data['event_id'] ?: null,
            'cover_image_path' => $coverPath,
        ];

        if ($existing) {
            $existing->update($payload);
            Audit::record('post.updated', "Updated the story \"{$existing->title}\".", $existing, Audit::changes($existing, self::AUDITED_VALUES));
            $this->flashMessage = 'Story updated.';
        } else {
            $post = Post::query()->create($payload + [
                'slug' => $this->uniqueSlug($data['title']),
                'user_id' => auth()->id(),
            ]);
            Audit::record('post.created', "Created the story \"{$post->title}\" as ".$post->status->label().'.', $post, [
                'category' => $post->category,
                'status' => $post->status,
            ]);
            $this->flashMessage = $isPublished ? 'Story published.' : 'Draft saved.';
        }

        // Only remove the old file once the database write has succeeded.
        if ($oldCoverPath && $oldCoverPath !== $coverPath) {
            Storage::disk('public')->delete($oldCoverPath);
        }

        $this->resetForm();
    }

    public function publish(int $id): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'update'), 403);

        $post = Post::query()->findOrFail($id);
        $post->update([
            'status' => PostStatus::Published,
            'published_at' => $post->published_at ?? now(),
        ]);
        Audit::record('post.published', "Published the story \"{$post->title}\".", $post, Audit::changes($post, self::AUDITED_VALUES));

        $this->flashMessage = "{$post->title} is now published.";
    }

    public function unpublish(int $id): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'update'), 403);

        $post = Post::query()->findOrFail($id);
        $post->update(['status' => PostStatus::Draft]);
        Audit::record('post.unpublished', "Moved the story \"{$post->title}\" back to drafts.", $post, Audit::changes($post, self::AUDITED_VALUES));

        $this->flashMessage = "{$post->title} is back in drafts.";
    }

    public function askDelete(int $id): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'delete'), 403);

        $this->confirmDeleteId = $id;
    }

    public function cancelDelete(): void
    {
        $this->confirmDeleteId = null;
    }

    public function delete(int $id): void
    {
        abort_unless(auth()->user()?->canDo('posts', 'delete'), 403);

        $post = Post::query()->findOrFail($id);
        $coverPath = $post->cover_image_path;
        $post->delete();

        Audit::record('post.deleted', "Deleted the story \"{$post->title}\".", $post, [
            'title' => $post->title,
            'slug' => $post->slug,
        ]);

        if ($coverPath) {
            Storage::disk('public')->delete($coverPath);
        }

        $this->confirmDeleteId = null;
        $this->flashMessage = 'Story deleted.';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    protected function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'story';
        $slug = $base;

        while (Post::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }

    protected function resetForm(): void
    {
        $this->editingId = null;
        $this->reset([
            'title', 'excerpt', 'body', 'category', 'status', 'published_at', 'event_id',
            'cover_image_path', 'cover_image_upload', 'remove_cover_image', 'showForm',
        ]);
        $this->resetErrorBag();
    }

    #[Computed]
    public function posts()
    {
        $query = Post::query()->with('author:id,name')->latest('id');

        if (PostStatus::tryFrom($this->statusFilter)) {
            $query->where('status', $this->statusFilter);
        }

        if (filled($this->search)) {
            $needle = '%'.$this->search.'%';
            $query->where(fn ($q) => $q->where('title', 'like', $needle)->orWhere('excerpt', 'like', $needle));
        }

        return $query->paginate(20);
    }

    /** @return array<string, int> */
    #[Computed]
    public function counts(): array
    {
        return [
            'all' => Post::query()->count(),
            'published' => Post::query()->where('status', PostStatus::Published->value)->count(),
            'draft' => Post::query()->where('status', PostStatus::Draft->value)->count(),
        ];
    }

    /** @return array<int, string> */
    #[Computed]
    public function eventOptions(): array
    {
        return Event::query()->orderByDesc('starts_at')->limit(100)->pluck('title', 'id')->all();
    }
}; ?>

@php
    $menuItem = 'flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-ink-700 transition hover:bg-cream-100 hover:text-heading';
    $field = 'mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30';
    $labelClass = 'block text-xs font-semibold uppercase tracking-[0.22em] text-label';
    $canUpdate = auth()->user()?->canDo('posts', 'update');
    $canDelete = auth()->user()?->canDo('posts', 'delete');
    $canStartNewsletter = auth()->user()?->canDo('newsletter', 'create');
@endphp

<div class="space-y-6">
    <div class="grid gap-3 sm:grid-cols-3">
        @foreach ([
            ['All stories', $this->counts['all'],       '',                                'quote', 'brand'],
            ['Published',   $this->counts['published'], PostStatus::Published->value,     'quote', 'green'],
            ['Drafts',      $this->counts['draft'],     PostStatus::Draft->value,         'inbox', 'amber'],
        ] as [$label, $count, $value, $icon, $palette])
            <x-admin.stat-card
                wire:click="$set('statusFilter', '{{ $value }}')"
                :icon="$icon"
                :label="$label"
                :value="(string) $count"
                :active="$statusFilter === $value"
                :palette="$palette"
            />
        @endforeach
    </div>

    <x-admin.section-header title="News & stories" :subtitle="$this->posts->total().' story(ies) in view'">
        <x-slot:actions>
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search stories" class="rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs text-ink-900 placeholder-ink-500/70 focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
            @if (auth()->user()?->canDo('posts', 'create'))
                <button type="button" wire:click="startCreate" class="btn btn-primary gap-2 px-4 py-2 text-xs">
                    <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                    New story
                </button>
            @endif
        </x-slot:actions>
    </x-admin.section-header>

    @if ($flashMessage)
        <div role="status" class="flex items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            <span>{{ $flashMessage }}</span>
            <button type="button" wire:click="$set('flashMessage', null)" class="text-green-700 hover:text-green-900" aria-label="Dismiss">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
            </button>
        </div>
    @endif

    <x-admin.modal :show="$showForm" :title="$editingId ? 'Edit story' : 'New story'" size="xl" onClose="cancel">
        <form wire:submit="save" class="space-y-5">
            <div>
                <label for="post_title" class="{{ $labelClass }}">Title</label>
                <input id="post_title" type="text" wire:model="title" required maxlength="200" class="{{ $field }}">
                @error('title') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="post_category" class="{{ $labelClass }}">Category</label>
                    <select id="post_category" wire:model="category" class="{{ $field }}">
                        @foreach (PostCategory::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                    @error('category') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="post_event" class="{{ $labelClass }}">Linked event <span class="font-normal normal-case tracking-normal text-ink-500">(optional)</span></label>
                    <select id="post_event" wire:model="event_id" class="{{ $field }}">
                        <option value="">None</option>
                        @foreach ($this->eventOptions as $id => $eventTitle)
                            <option value="{{ $id }}">{{ $eventTitle }}</option>
                        @endforeach
                    </select>
                    @error('event_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div>
                <label for="post_excerpt" class="{{ $labelClass }}">Summary <span class="font-normal normal-case tracking-normal text-ink-500">(optional · shown on cards and in search results)</span></label>
                <textarea id="post_excerpt" wire:model="excerpt" rows="2" maxlength="500" class="{{ $field }}"></textarea>
                @error('excerpt') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="post_body" class="{{ $labelClass }}">Story</label>
                <textarea id="post_body" wire:model="body" rows="12" required class="{{ $field }}"></textarea>
                <p class="mt-1 text-xs text-ink-500">Leave a blank line between paragraphs. Formatting: **bold**, *italic*, ## heading, - list item, [link text](https://example.org).</p>
                @error('body') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <span class="{{ $labelClass }}">Cover image <span class="font-normal normal-case tracking-normal text-ink-500">(optional)</span></span>
                <div class="mt-2 flex flex-wrap items-center gap-4">
                    @php
                        $previewUrl = null;
                        if ($cover_image_upload && ! $errors->has('cover_image_upload')) {
                            $previewUrl = $cover_image_upload->temporaryUrl();
                        } elseif (filled($cover_image_path) && ! $remove_cover_image) {
                            $previewUrl = \App\Support\MediaUrl::for($cover_image_path);
                        }
                    @endphp
                    <div class="grid h-24 w-40 place-items-center overflow-hidden rounded-2xl border border-dashed border-cream-300 bg-cream-100 text-ink-500">
                        @if ($previewUrl)
                            <img src="{{ $previewUrl }}" alt="Cover image preview" class="size-full object-cover">
                        @else
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="m4 17 5-5 4 4 3-3 4 4M4 5h16v14H4z"/></svg>
                        @endif
                    </div>
                    <div class="flex flex-col gap-2">
                        <label class="inline-flex cursor-pointer items-center gap-2 self-start rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs font-semibold text-ink-700 transition hover:border-heading hover:text-heading">
                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 16V4m0 0 4 4m-4-4-4 4M4 20h16"/></svg>
                            {{ $cover_image_upload || filled($cover_image_path) ? 'Replace image' : 'Upload image' }}
                            <input type="file" wire:model="cover_image_upload" accept="image/png,image/jpeg,image/webp" class="hidden">
                        </label>
                        @if (filled($cover_image_path) && ! $cover_image_upload && ! $remove_cover_image)
                            <button type="button" wire:click="$set('remove_cover_image', true)" class="text-left text-xs font-semibold text-red-600 hover:text-red-700">Remove current image</button>
                        @endif
                        @if ($remove_cover_image)
                            <p class="text-xs text-red-600">Image will be removed on save. <button type="button" wire:click="$set('remove_cover_image', false)" class="font-semibold text-label hover:text-heading">Undo</button></p>
                        @endif
                        <p class="text-xs text-ink-500">PNG, JPEG, or WebP, up to 5 MB. A wide (landscape) photo works best.</p>
                        <div wire:loading wire:target="cover_image_upload" class="text-xs text-label">Uploading…</div>
                    </div>
                </div>
                @error('cover_image_upload') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="post_status" class="{{ $labelClass }}">Status</label>
                    <select id="post_status" wire:model="status" class="{{ $field }}">
                        @foreach (PostStatus::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                    @error('status') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="post_published_at" class="{{ $labelClass }}">Publish date <span class="font-normal normal-case tracking-normal text-ink-500">(optional)</span></label>
                    <input id="post_published_at" type="datetime-local" wire:model="published_at" class="{{ $field }}">
                    <p class="mt-1 text-xs text-ink-500">Leave blank to publish straight away. A future date schedules the story.</p>
                    @error('published_at') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex flex-wrap gap-3 pt-2">
                <button type="submit" wire:loading.attr="disabled" class="btn btn-primary px-6 py-3 text-sm disabled:opacity-60">
                    <span wire:loading.remove wire:target="save">{{ $editingId ? 'Save changes' : 'Save story' }}</span>
                    <span wire:loading wire:target="save">Saving…</span>
                </button>
                <button type="button" wire:click="cancel" class="btn btn-ghost px-6 py-3 text-sm">Cancel</button>
            </div>
        </form>
    </x-admin.modal>

    <div class="overflow-x-auto rounded-3xl border border-cream-300 bg-surface shadow-[0_8px_30px_-15px_rgba(0,4,78,0.08)]">
        <table class="w-full text-sm">
            <thead class="bg-cream-100/60 text-xs uppercase tracking-[0.18em] text-ink-500">
                <tr>
                    <th class="px-5 py-3 text-left font-semibold">Story</th>
                    <th class="px-5 py-3 text-left font-semibold">Category</th>
                    <th class="px-5 py-3 text-left font-semibold">Status</th>
                    <th class="px-5 py-3 text-left font-semibold">Publish date</th>
                    <th class="px-5 py-3 text-right font-semibold">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->posts as $post)
                    <tr wire:key="post-{{ $post->id }}" class="border-t border-cream-200 align-top transition hover:bg-cream-100/40">
                        <td class="max-w-xl px-5 py-3">
                            <p class="font-semibold text-ink-900">{{ $post->title }}</p>
                            <p class="mt-0.5 line-clamp-2 text-xs text-ink-500">{{ $post->summary(140) }}</p>
                            @if ($post->author)
                                <p class="mt-1 text-[11px] text-ink-500">By {{ $post->author->name }}</p>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-5 py-3 text-ink-700">{{ $post->category->label() }}</td>
                        <td class="px-5 py-3">
                            @if ($post->status === PostStatus::Published && $post->published_at?->isFuture())
                                <x-admin.status-pill palette="blue" label="Scheduled" />
                            @else
                                <x-admin.status-pill :palette="$post->status->palette()" :label="$post->status->label()" />
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-5 py-3 text-ink-700">{{ $post->published_at?->format('M j, Y H:i') ?? '—' }}</td>
                        <td class="px-5 py-3 text-right">
                            @if ($confirmDeleteId === $post->id)
                                <div class="inline-flex items-center gap-2">
                                    <button type="button" wire:click="delete({{ $post->id }})" class="inline-flex items-center rounded-lg bg-red-600 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-red-700">Confirm delete</button>
                                    <button type="button" wire:click="cancelDelete" class="btn btn-ghost px-3 py-1.5 text-xs">Cancel</button>
                                </div>
                            @else
                                <x-admin.actions-menu>
                                    @if ($post->isLive())
                                        <a href="{{ route('posts.show', $post) }}" target="_blank" rel="noopener" class="{{ $menuItem }}">View on site</a>
                                        @if ($canStartNewsletter)
                                            <a href="{{ route('admin.newsletter.campaigns', ['post' => $post->id]) }}" class="{{ $menuItem }}" wire:navigate>Start a newsletter from this</a>
                                        @endif
                                    @endif
                                    @if ($canUpdate)
                                        <button type="button" wire:click="startEdit({{ $post->id }})" @click="open = false" class="{{ $menuItem }}">Edit</button>
                                        @if ($post->status === PostStatus::Published)
                                            <button type="button" wire:click="unpublish({{ $post->id }})" @click="open = false" class="{{ $menuItem }}">Move to drafts</button>
                                        @else
                                            <button type="button" wire:click="publish({{ $post->id }})" @click="open = false" class="{{ $menuItem }}">Publish</button>
                                        @endif
                                    @endif
                                    @if ($canDelete)
                                        <button type="button" wire:click="askDelete({{ $post->id }})" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-red-600 transition hover:bg-red-50">Delete</button>
                                    @endif
                                </x-admin.actions-menu>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-5 py-10 text-center text-sm text-ink-500">
                            No stories yet.
                            @if (auth()->user()?->canDo('posts', 'create'))
                                Click <strong class="font-semibold text-ink-900">New story</strong> to write the first one.
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $this->posts->links() }}</div>
</div>
