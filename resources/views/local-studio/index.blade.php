@extends('layouts.app')
@section('title','Local Studio · DreamCover')
@section('styles')
@foreach(['vector','local-studio'] as $sheet)
<link rel="stylesheet" href="{{ asset('css/'.$sheet.'.css') }}?v={{ filemtime(public_path('css/'.$sheet.'.css')) }}">
@endforeach
@endsection
@section('content')
@php($current=$projects->firstWhere('id',request()->integer('project')))
<div id="vs" class="local" data-url="{{ route('local.index',[],false) }}" data-id="{{ $current?->id }}">
    <div class="vbar">
        <h1><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><rect x="2" y="3" width="20" height="18" rx="4"/><circle cx="8" cy="9" r="2"/><path d="M3 18l5-5 3 3 5-7 6 8"/></svg>Local Studio</h1>
        <select id="projects" aria-label="Projects"><option value="">Choose project</option>
            @foreach($projects as $item)<option value="{{ $item->id }}" @selected($current?->is($item))>{{ $item->name }}</option>@endforeach
        </select>
        <button id="create">＋ New project</button>
        @if($current)
            <button id="rename">Rename</button>
            <span id="storageState" aria-live="polite"></span>
            <a id="archive" hidden href="{{ route('local.index',[],false) }}/{{ $current->id }}/archive">Download all ↓</a>
            <button id="deleteProject" class="danger">Delete project</button>
        @endif
    </div>
    @if(!$current)
        <section class="welcome">
            <div class="intro">
                <small>LOCAL STUDIO</small>
                <h2>Start a visual project</h2>
                <p>Keep your images, references and videos together. Each project has its own library.</p>
                <button class="primary" id="start">＋ New project</button>
            </div>
            @if($projects->count())
                <h2>Recent projects</h2>
                <div class="recents">
                @foreach($projects->take(8) as $item)
                    <a href="?project={{ $item->id }}">
                        @if($item->preview_id)
                            <img loading="lazy" alt="" src="{{ route('local.index',[],false) }}/{{ $item->id }}/asset/{{ $item->preview_id }}/thumbnail?v=jpg">
                        @else <span class="blank">◇</span> @endif
                        <strong>{{ $item->name }}</strong><small>{{ $item->updated_at->diffForHumans() }}</small>
                    </a>
                @endforeach
                </div>
            @endif
        </section>
    @else
        <div class="vframe">
            <aside class="vchat">
                <div class="vhead switch"><button data-mode="image" class="selected">Images</button><button data-mode="video">Video</button></div>
                <form id="compose">
                    <fieldset id="controls" disabled>
                        <label>Model<select id="engine" required><option value="">Connecting to hub…</option></select></label>
                        <div id="params"></div>
                        <label>Seed <input id="seed" type="number" min="0" max="9007199254740988" placeholder="Random"></label>
                        <div id="frames" hidden></div>
                        <div id="references"></div>
                        <div id="batch" class="vrow">Images
                            @for($i=1;$i<=4;$i++)<button type="button" data-count="{{ $i }}">{{ $i }}</button>@endfor
                        </div>
                        <div class="vrow spread"><h2 id="promptCount"></h2><button type="button" class="ai" id="assist">✦ Generate prompts</button></div>
                        <div id="prompts"></div>
                        <button class="primary" id="submitRun">Generate</button>
                        <p id="hint"></p>
                    </fieldset>
                </form>
                <div id="message" role="status" hidden></div>
            </aside>
            <section class="vcenter">
                <div class="vhead">
                    <div><h2>Project results</h2><small id="summary"></small></div>
                    <div class="vrow"><select id="filter" aria-label="Filter results">
                        <option value="">All results</option><option value="image">Images</option><option value="video">Videos</option>
                        <option value="upscaled">Upscaled</option><option value="upload">Uploads</option><option value="history">Run history</option>
                    </select><button id="upload">＋ Upload</button></div>
                </div>
                <div id="results"><p>Loading project…</p></div>
                <div class="vfoot"><div class="usage"><span id="queue" aria-live="polite"></span><span id="diskUsage"></span></div><button id="refresh">Refresh</button></div>
            </section>
        </div>
        <input type="file" accept="image/png,image/jpeg,image/webp" multiple hidden id="files">
        <dialog id="picker">
            <div class="vrow spread"><h2 id="pickTitle">Project images</h2><button data-close>Done</button></div>
            <div class="vrow"><select id="sourceFilter" aria-label="Image source"><option value="">All images</option><option value="upload">Uploads</option><option value="image">Generated</option><option value="upscaled">Upscaled</option></select>
                <button id="pickUpload">＋ Upload</button><button id="paste">Paste image</button></div>
            <p>Drop files here or paste from your clipboard.</p><div id="choices"></div>
            <p id="pickStatus" role="status"></p>
        </dialog>
        <dialog id="preview" aria-labelledby="previewName">
            <div class="vrow preview-bar">
                <button type="button" id="zoom" aria-controls="large" aria-pressed="false" title="View at actual size">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <circle cx="10" cy="10" r="7"/><path d="M15 15l6 6M7 10h6"/><path class="plus" d="M10 7v6"/>
                    </svg>
                    <span id="zoomLabel">100%</span>
                </button>
                <h2 id="previewName"></h2>
                <button data-close>Close</button>
            </div>
            <div id="large" tabindex="0" aria-label="Image preview"></div>
            <div id="details"></div>
        </dialog>
        <dialog id="writer">
            <form id="write">
                <div class="vrow spread"><h2 id="writeTitle"></h2><button type="button" data-close>Close</button></div>
                <label>OpenRouter model<select id="llm" required></select></label>
                <label>Instructions<textarea id="instructions" required maxlength="6000" rows="6" placeholder="Describe the subject, style and how the variations should differ."></textarea></label>
                <label><input type="checkbox" id="includeSettings" checked> Include generation settings</label>
                <label><input type="checkbox" id="includeRefs"> Send selected images to this vision model</label>
                <small>Uses OpenRouter. Replaces the prompt fields for review before generation.</small>
                <p id="writeStatus" role="status"></p>
                <button class="primary" id="populate">Fill prompts</button>
            </form>
        </dialog>
    @endif
    <dialog id="projectDialog"><form id="newForm">
        <h2 id="projectTitle">New project</h2><label>Project name<input id="projectName" required maxlength="120" autofocus></label>
        <p id="nameError" role="alert"></p><div class="vrow"><button type="button" data-close>Cancel</button><button class="primary">Save project</button></div>
    </form></dialog>
    <div id="notice" role="alert" hidden></div>
</div>
@endsection
@section('scripts')
<script type="module" src="{{ asset('js/local-studio.js') }}?v={{ filemtime(public_path('js/local-studio.js')) }}"></script>
@endsection
