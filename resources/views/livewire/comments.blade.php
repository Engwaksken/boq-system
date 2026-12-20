<div id="comments">
    <x-ui.card :title="__('Comments')" icon="fa-comments" :subtitle="__('Type @ and a name to notify someone on this project.')" :padded="false">
        <form wire:submit="post" class="border-b border-slate-100 p-4">
            <x-ui.field :label="__('Add a comment')" for="comment-body-{{ $boqId ?? 'p' }}" error="body">
                <textarea id="comment-body-{{ $boqId ?? 'p' }}" wire:model="body" rows="2" maxlength="5000" class="boq-field boq-textarea @error('body') has-error @enderror" placeholder="{{ __('e.g. @Jane please confirm the steel rate') }}"></textarea>
            </x-ui.field>
            <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-slate-500">
                    {{ __('People on this project:') }}
                    @foreach($members as $member)
                        <button type="button" class="boq-link-button" title="{{ __('Mention :name', ['name' => $member->name]) }}" x-on:click.prevent="$wire.set('body', ($wire.body || '') + '@' + @js($member->name) + ' ')">{{ $member->name }}</button>@if(! $loop->last), @endif
                    @endforeach
                </p>
                <x-ui.button type="submit" icon="fa-paper-plane" loading="post">{{ __('Post') }}</x-ui.button>
            </div>
        </form>

        @if($comments->isEmpty())
            <x-ui.empty-state icon="fa-comments" :title="__('No comments yet.')" />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach($comments as $comment)
                    <li class="px-5 py-3" wire:key="comment-{{ $comment->id }}">
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-xs text-slate-500">
                                <span class="font-semibold text-slate-800">{{ $comment->user?->name ?? __('A former member') }}</span>
                                · <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ \App\Support\Format::date($comment->created_at, true) }}</time>
                            </p>
                            @if($comment->user_id === auth()->id() || auth()->user()->hasPermission('projects.edit'))
                                <button type="button" class="boq-btn-ghost boq-btn-sm" wire:click="delete({{ $comment->id }})" wire:confirm="{{ __('Delete this comment?') }}" title="{{ __('Delete') }}"><i class="fas fa-trash" aria-hidden="true"></i><span class="sr-only">{{ __('Delete') }}</span></button>
                            @endif
                        </div>
                        <p class="mt-1 whitespace-pre-line text-sm text-slate-800 [overflow-wrap:anywhere]">{{ $comment->body }}</p>
                        @if($comment->photos->isNotEmpty())
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach($comment->photos as $photo)
                                    <a href="{{ route('comment-photos.show', $photo) }}" target="_blank" rel="noopener" class="block overflow-hidden rounded-lg border border-slate-200" title="{{ __('Open photo') }}">
                                        <img src="{{ route('comment-photos.show', $photo) }}" alt="{{ __('Site photo') }}" loading="lazy" class="h-20 w-20 object-cover">
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if($total > $comments->count())
                <div class="border-t border-slate-100 px-5 py-3"><button type="button" class="boq-link-button" wire:click="showMore">{{ __('Show older comments') }}</button></div>
            @endif
        @endif
    </x-ui.card>
</div>
