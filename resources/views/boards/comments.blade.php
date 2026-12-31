@php
    /** @var \Illuminate\Database\Eloquent\Collection<int, \Statikbe\FilamentVoight\Models\BoardCardComment> $comments */
@endphp
@if ($comments->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">{{ voightTrans('models.board.comments.empty') }}</p>
@else
    <ol class="space-y-4 text-sm">
        @foreach ($comments as $comment)
            <li>
                <p class="text-gray-500 dark:text-gray-400">
                    <span class="font-medium text-gray-950 dark:text-white">{{ $comment->authorName() }}</span>
                    ·
                    <time datetime="{{ $comment->created_at?->toIso8601String() }}">{{ $comment->created_at?->format('Y-m-d H:i') }}</time>
                </p>
                <p class="mt-1 whitespace-pre-wrap break-words text-gray-700 dark:text-gray-300">{{ $comment->body }}</p>
            </li>
        @endforeach
    </ol>
@endif
