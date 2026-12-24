{{--
    Revision Ladder capture widget (repetitive-feature.md §4.0).

    Include once per logged study block:
        @include('partials.add-to-revision', [
            'blockKey'  => $block->id,          // numeric id, 'srv_N', or external_id
            'blockTitle'=> $block->reason ?? '',
            'decks'     => $revisionDecks,      // collection of deck names
        ])

    Renders a "📚 Revision" button + deck-chip popover. Filing a block POSTs
    JSON to revisions.capture; on success the button swaps to an Undo button
    (the spec's misclick safety net). All handlers are delegated and the init
    script is guarded, so including this partial many times on one page is
    cheap and safe.
--}}
@php
    $revisionDecks = $decks ?? collect();
    // Schedule presets (spec §3): picked per capture; the topic stores its
    // own ladder copy so config changes never rewrite existing schedules.
    $revisionPresets = config('revision.presets', [
        'light' => [1, 3, 7],
        'standard' => [3, 7, 30],
        'deep' => [3, 7, 30, 90],
    ]);
    $defaultSchedule = array_key_exists('standard', $revisionPresets)
        ? 'standard'
        : (string) array_key_first($revisionPresets);
@endphp
{{-- Blade's {{ }} already HTML-escapes; a second e() would double-escape
     external-id keys containing & or quotes and break server resolution. --}}
<div class="relative inline-block" data-revision-capture
     data-block-key="{{ (string) $blockKey }}"
     data-schedule="{{ $defaultSchedule }}">
    <button type="button" data-revision-toggle
            title="Add this study block to your revision ladder"
            aria-label="Add to revision"
            class="inline-flex items-center gap-1 rounded-md border border-slate-700 hover:border-[var(--chrono-orange)]/60 hover:text-[var(--chrono-orange)] px-2 py-1 text-xs text-slate-300 transition-colors">
        <span aria-hidden="true">📚</span> Revision
    </button>

    <div data-revision-popover
         class="hidden absolute right-0 z-40 mt-1 w-64 rounded-xl border border-slate-700 bg-slate-900 p-2.5 shadow-2xl">
        <p class="px-1 pb-1.5 text-[0.6rem] uppercase tracking-wider text-slate-500">Schedule</p>
        <div class="mb-2.5 flex flex-wrap gap-1">
            @foreach ($revisionPresets as $scheduleKey => $scheduleDays)
                <button type="button" data-revision-schedule="{{ $scheduleKey }}"
                        title="Review after {{ implode(', then after ', $scheduleDays) }} days"
                        class="rounded-full border px-2 py-0.5 text-[0.7rem] transition-colors {{ $scheduleKey === $defaultSchedule ? 'border-[var(--chrono-orange)]/60 bg-[var(--chrono-orange)]/15 text-[var(--chrono-orange)]' : 'border-slate-700 text-slate-400 hover:text-slate-200' }}">
                    {{ ucfirst($scheduleKey) }} · {{ implode('→', $scheduleDays) }}d
                </button>
            @endforeach
        </div>

        <p class="px-1 pb-1.5 text-[0.6rem] uppercase tracking-wider text-slate-500">Add to deck</p>

        @if ($revisionDecks->isNotEmpty())
            <div class="flex flex-wrap gap-1">
                @foreach ($revisionDecks as $deck)
                    <button type="button" data-revision-deck="{{ $deck }}"
                            class="rounded-full border border-cyan-500/30 bg-cyan-500/10 px-2 py-0.5 text-[0.7rem] text-cyan-200 hover:bg-cyan-500/25 transition-colors">
                        {{ $deck }}
                    </button>
                @endforeach
            </div>
        @else
            <p class="px-1 pb-1 text-[0.7rem] text-slate-500">No decks yet — create one below.</p>
        @endif

        <form data-revision-newdeck class="mt-2 flex items-center gap-1">
            <input type="text" data-revision-newdeck-input maxlength="120" placeholder="New deck…"
                   class="w-full rounded-md border border-slate-700 bg-slate-950/60 px-2 py-1 text-xs text-slate-200 placeholder:text-slate-600 focus:border-[var(--chrono-orange)]/60 focus:outline-none">
            <button type="submit"
                    class="shrink-0 rounded-md border border-slate-700 hover:border-[var(--chrono-orange)]/60 hover:text-[var(--chrono-orange)] px-2 py-1 text-xs text-slate-300 transition-colors">
                Add
            </button>
        </form>
    </div>
</div>

@once
    <script>
        (() => {
            if (window.__revisionCaptureInit) return;
            window.__revisionCaptureInit = true;

            const csrf = () =>
                document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            const toast = (message, tone) => {
                if (window.showToast) { window.showToast(message, { tone: tone || 'success' }); return; }
                console.info('[revision]', message);
            };

            const closeAll = (except) => {
                document.querySelectorAll('[data-revision-capture]').forEach((wrap) => {
                    if (wrap === except) return;
                    wrap.querySelector('[data-revision-popover]')?.classList.add('hidden');
                });
            };

            const captureUrl = @json(route('revisions.capture'));

            const capture = async (wrap, deck) => {
                const key = wrap.dataset.blockKey;
                if (!key || wrap.dataset.busy === '1') return;
                wrap.dataset.busy = '1';

                try {
                    const res = await window.axios.post(captureUrl, {
                        time_block_key: key,
                        deck: deck,
                        schedule: wrap.dataset.schedule || '',
                    }, {
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
                    });

                    const data = res.data || {};
                    closeAll(null);

                    if (data.already) {
                        toast(data.message || 'Already captured.', 'warn');
                        return;
                    }

                    toast(data.message || 'Added to revision.', 'success');

                    // Misclick safety net (spec §4.0): swap the button for Undo.
                    const toggle = wrap.querySelector('[data-revision-toggle]');
                    if (toggle && data.undo_url) {
                        const form = document.createElement('form');
                        form.method = 'POST';
                        form.action = data.undo_url;
                        form.className = 'inline-flex';

                        const token = document.createElement('input');
                        token.type = 'hidden';
                        token.name = '_token';
                        token.value = csrf();
                        form.appendChild(token);

                        const btn = document.createElement('button');
                        btn.type = 'submit';
                        btn.title = 'Undo this capture';
                        btn.className = 'inline-flex items-center gap-1 rounded-md border border-amber-500/40 hover:border-amber-400 hover:bg-amber-500/10 px-2 py-1 text-xs text-amber-300 transition-colors';
                        btn.textContent = '↩ Undo';
                        form.appendChild(btn);

                        toggle.replaceWith(form);
                    }
                } catch (err) {
                    const message = err?.response?.data?.message
                        || 'Could not add to revision — please try again.';
                    toast(message, 'error');
                } finally {
                    wrap.dataset.busy = '0';
                }
            };

            document.addEventListener('click', (e) => {
                const toggle = e.target.closest('[data-revision-toggle]');
                if (toggle) {
                    const wrap = toggle.closest('[data-revision-capture]');
                    const popover = wrap?.querySelector('[data-revision-popover]');
                    if (!popover) return;
                    const isHidden = popover.classList.contains('hidden');
                    closeAll(wrap);
                    popover.classList.toggle('hidden', !isHidden);
                    return;
                }

                const chip = e.target.closest('[data-revision-deck]');
                if (chip) {
                    const wrap = chip.closest('[data-revision-capture]');
                    if (wrap) capture(wrap, chip.dataset.revisionDeck);
                    return;
                }

                // Schedule preset chip: remember the choice on the wrapper;
                // the next deck-chip click captures with this ladder.
                const scheduleChip = e.target.closest('[data-revision-schedule]');
                if (scheduleChip) {
                    const wrap = scheduleChip.closest('[data-revision-capture]');
                    if (!wrap) return;
                    wrap.dataset.schedule = scheduleChip.dataset.revisionSchedule;
                    wrap.querySelectorAll('[data-revision-schedule]').forEach((chip) => {
                        const active = chip === scheduleChip;
                        chip.classList.toggle('border-[var(--chrono-orange)]/60', active);
                        chip.classList.toggle('bg-[var(--chrono-orange)]/15', active);
                        chip.classList.toggle('text-[var(--chrono-orange)]', active);
                        chip.classList.toggle('border-slate-700', !active);
                        chip.classList.toggle('text-slate-400', !active);
                    });
                    return;
                }

                // Click anywhere else closes open popovers.
                if (!e.target.closest('[data-revision-popover]')) closeAll(null);
            });

            document.addEventListener('submit', (e) => {
                const form = e.target.closest('[data-revision-newdeck]');
                if (!form) return;
                e.preventDefault();
                const wrap = form.closest('[data-revision-capture]');
                const input = form.querySelector('[data-revision-newdeck-input]');
                const deck = (input?.value || '').trim();
                if (!wrap || deck === '') return;
                capture(wrap, deck);
            });
        })();
    </script>
@endonce