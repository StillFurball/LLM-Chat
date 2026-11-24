{{-- Opening the review on a phone also closes the slide-over sidebar this card lives in. --}}
<section
    class="shrink-0 rounded-xl border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-800"
    aria-labelledby="cv-scanner-heading"
    x-data="{ closeOnMobile() { window.innerWidth < 1024 && $dispatch('flux-sidebar-toggle') } }"
>
    @php($scan = $this->scan)

    <div class="flex items-center justify-between gap-2">
        <flux:heading size="sm" id="cv-scanner-heading" class="flex items-center gap-1.5">
            <flux:icon.document-magnifying-glass variant="micro" class="text-zinc-500 dark:text-zinc-400" />
            {{ __('Pindai CV') }}
        </flux:heading>

        @if ($scan && ! $scan->isRunning())
            <flux:button wire:click="dismiss" size="xs" variant="subtle" icon="x-mark" :aria-label="__('Tutup hasil pindai')" />
        @endif
    </div>

    @if (! $scan)
        <flux:text size="sm" class="mt-1">{{ __('Unggah CV (.docx, .txt, .md) untuk diperiksa dan diulas AI di latar belakang.') }}</flux:text>

        <label
            class="mt-3 flex cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed border-zinc-300 px-3 py-2.5 text-sm font-medium text-zinc-700 transition-colors focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-accent hover:border-accent hover:text-accent-content dark:border-zinc-600 dark:text-zinc-200"
        >
            <input type="file" wire:model="cv" accept=".docx,.txt,.md" class="sr-only">

            <span wire:loading.remove wire:target="cv" class="flex items-center gap-2">
                <flux:icon.arrow-up-tray variant="micro" />
                {{ __('Pilih file CV') }}
            </span>

            <span wire:loading.flex wire:target="cv" class="items-center gap-2">
                <flux:icon.loading variant="micro" />
                Mengunggah...
            </span>
        </label>

        <flux:error name="cv" class="mt-2" />
    @else
        <p class="mt-1 truncate text-sm text-zinc-600 dark:text-zinc-300" title="{{ $scan->file_name }}">{{ $scan->file_name }}</p>

        @if ($scan->isRunning())
            {{-- Polling lives on this element only, so it stops by itself once the scan is no longer running. --}}
            <div wire:poll.1s class="mt-3 flex flex-col gap-1.5">
                <div
                    role="progressbar"
                    aria-label="{{ __('Progres pemindaian CV') }}"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-valuenow="{{ $scan->progress }}"
                    class="h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700"
                >
                    <div
                        class="h-full rounded-full bg-accent transition-[width] duration-700 ease-out motion-safe:animate-pulse"
                        style="width: {{ max($scan->progress, 3) }}%"
                    ></div>
                </div>

                <div class="flex justify-between gap-2 text-xs text-zinc-500 dark:text-zinc-400" aria-live="polite">
                    <span>{{ $scan->step ?? __('Menunggu antrean') }}</span>
                    <span class="tabular-nums">{{ $scan->progress }}%</span>
                </div>
            </div>
        @elseif ($scan->status === \App\Models\CvScan::STATUS_FAILED)
            <flux:callout variant="danger" icon="exclamation-triangle" :heading="$scan->error" class="mt-3" role="alert" />
        @else
            <ul class="mt-3 flex flex-col gap-1 text-sm">
                @foreach ($scan->checks ?? [] as $check)
                    <li wire:key="check-{{ $loop->index }}" class="flex items-center gap-2">
                        @if ($check['passed'])
                            <flux:icon.check-circle variant="micro" class="shrink-0 text-green-600 dark:text-green-400" />
                            <span class="sr-only">{{ __('Ada:') }}</span>
                        @else
                            <flux:icon.x-circle variant="micro" class="shrink-0 text-red-600 dark:text-red-400" />
                            <span class="sr-only">{{ __('Belum ada:') }}</span>
                        @endif
                        <span class="text-zinc-700 dark:text-zinc-200">{{ $check['label'] }}</span>
                    </li>
                @endforeach
            </ul>

            <flux:text size="sm" class="mt-2">{{ __(':count kata', ['count' => $scan->word_count]) }}</flux:text>

            @if ($scan->chat_session_id)
                <flux:button wire:click="openReview" x-on:click="closeOnMobile()" size="sm" variant="primary" icon="chat-bubble-left-right" class="mt-3 w-full">
                    {{ __('Buka ulasan AI di chat') }}
                </flux:button>
            @else
                <flux:text size="sm" class="mt-2">{{ __('Ulasan AI belum tersedia karena layanan AI tidak terjangkau.') }}</flux:text>
            @endif
        @endif
    @endif
</section>
