@extends('layouts.app')

@section('page_title', 'Restore backup')

@section('content')
    @php
        $user = auth()->user();
    @endphp

    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <a href="{{ route('settings.show') }}" class="text-xs uppercase tracking-[0.2em] text-slate-500 hover:text-[var(--chrono-blue)]">
                ← Back to settings
            </a>
            <h1 class="mt-3 font-display text-2xl uppercase tracking-[0.2em] text-slate-100">Restore from a backup file</h1>
            <p class="mt-2 text-sm text-slate-400">
                Server data lost, or you switched devices? Upload a backup JSON file you received by email
                and we'll put the missing data back — exactly as it was.
            </p>
        </div>

        <section class="chrono-panel rounded-2xl p-6 md:p-8">
            <h2 class="font-display text-xs uppercase tracking-[0.3em] text-slate-400 mb-3">How the restore works</h2>
            <ul class="space-y-2 text-xs text-slate-400 leading-relaxed">
                <li class="flex gap-2">
                    <span class="text-[var(--chrono-blue)]" aria-hidden="true">1.</span>
                    <span><strong class="text-slate-200">Upload the complete file.</strong> You don't need to trim it —
                    the file can cover your whole history.</span>
                </li>
                <li class="flex gap-2">
                    <span class="text-[var(--chrono-blue)]" aria-hidden="true">2.</span>
                    <span><strong class="text-slate-200">Only missing days are written.</strong> If just 10 days were lost,
                    those 10 days are backfilled. Any day the server already has is left exactly as it is —
                    your live data always wins, and nothing is ever duplicated.</span>
                </li>
                <li class="flex gap-2">
                    <span class="text-[var(--chrono-blue)]" aria-hidden="true">3.</span>
                    <span><strong class="text-slate-200">Today is never touched.</strong> Blocks for today (and any future
                    date) in the file are skipped, since today is still in progress.</span>
                </li>
                <li class="flex gap-2">
                    <span class="text-[var(--chrono-blue)]" aria-hidden="true">4.</span>
                    <span><strong class="text-slate-200">Labels, goals, rules and Revision Ladder topics come back too.</strong> Existing ones are
                    kept; missing ones are recreated and linked to the restored blocks. Goal history logs and review
                    history return with their recreated parents.</span>
                </li>
                <li class="flex gap-2">
                    <span class="text-[var(--chrono-blue)]" aria-hidden="true">5.</span>
                    <span><strong class="text-slate-200">Only for your account.</strong> The file must have been exported
                    for <span class="text-slate-200">{{ $user->email }}</span> — backups from other accounts are rejected.</span>
                </li>
            </ul>
        </section>

        <section class="chrono-panel rounded-2xl p-6 md:p-8">
            <form method="POST" action="{{ route('backup.restore.store') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf

                <div>
                    <label class="block text-xs uppercase tracking-[0.2em] text-slate-400 mb-1" for="backup_file">Backup file (.json)</label>
                    <input id="backup_file" name="backup_file" type="file" accept=".json,application/json,text/plain" required
                        class="w-full text-sm text-slate-300 file:mr-4 file:rounded-lg file:border-0 file:bg-[var(--chrono-blue)]/10 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-[var(--chrono-blue)] hover:file:bg-[var(--chrono-blue)]/20
                               rounded-lg border border-dashed border-slate-700 bg-slate-900/40 px-3 py-3">
                    <p class="mt-1 text-[0.65rem] text-slate-500">
                        The attachment from your backup email — filename looks like
                        <span class="font-digital">chrono-backup-user…-to-….json</span>. Maximum 10&nbsp;MB.
                        You can open it in any text editor first if you want to check the dates inside.
                    </p>
                    @error('backup_file')
                        <p class="mt-2 rounded-lg border border-rose-500/30 bg-rose-500/10 px-3 py-2 text-xs text-rose-300">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <button type="submit"
                        class="rounded-lg bg-[var(--chrono-blue)] text-slate-950 font-semibold px-4 py-2 text-sm">
                        Upload &amp; restore missing data
                    </button>
                    <span class="text-[0.65rem] text-slate-500">
                        Nothing is overwritten — only days the server is missing are added back.
                    </span>
                </div>
            </form>
        </section>
    </div>
@endsection