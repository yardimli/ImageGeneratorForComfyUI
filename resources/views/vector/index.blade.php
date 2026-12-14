@extends('layouts.app')
@section('title','Vector Studio · DreamCover')
@section('styles')
<link rel="stylesheet" href="{{ asset('css/vector.css') }}?v={{ filemtime(public_path('css/vector.css')) }}">
@endsection
@section('content')
<div id="vs" data-url="{{ route('vector.index', [], false) }}">
    <div class="vbar">
        <h1><svg width="26" height="26" viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 4h20M4 20Q13 -10 22 20"/><path fill="white" d="M1 18h5v5H1zM20 18h5v5h-5zM10 1h6v6h-6z"/></svg>Vector Studio</h1>
        <select id="projects" aria-label="Projects"><option value="">Choose project</option>
            @foreach($projects as $project)<option value="{{ $project->id }}">{{ $project->name }}</option>@endforeach
        </select>
        <button id="create">＋ New project</button>
        <span id="storageState"></span>
        <button id="sync" hidden>Retry backup</button>
        <button id="clean" disabled>Clear local files</button>
        <a id="archive" hidden>Download all ↓</a>
    </div>
    <div class="vframe">
        <aside class="vchat">
            <div class="vhead"><h2>Project history</h2><span id="count"></span></div>
            <div id="history"></div>
            <form id="composer">
                <div id="refs"></div>
                <textarea id="prompt" placeholder="Describe your illustration or the changes you’d like…" maxlength="6000" required aria-label="Prompt"></textarea>
                <div class="vrow" id="imageActions">
                    <button type="button" id="attach">＋ Add images</button>
                    <button type="button" id="pasteImage" title="Paste an image from the clipboard, or use Ctrl+V / ⌘V in the prompt">Paste image</button>
                    <small>Up to 4</small>
                </div>
                <input type="file" id="images" accept="image/png,image/jpeg,image/webp" multiple hidden>
                <div class="vsettings">
                    <label>Model<select id="model" required @disabled(!$models)>
                        @forelse($models as $id=>$name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @empty
                            <option value="">Models unavailable</option>
                        @endforelse
                    </select></label>
                    <label>Thinking<select id="effort"><option value="low">Light</option><option value="medium">Medium</option></select></label>
                </div>
                @unless($models)<small>OpenRouter models unavailable. Reload to retry.</small>@endunless
                <button class="primary" id="generate">Generate vector ↗</button>
            </form>
        </aside>
        <section class="vcenter">
            <div class="vtools">
                <div id="formats">@foreach(['edit'=>'Edit','svg'=>'SVG','proof'=>'EPS','png'=>'PNG'] as $id=>$label)<button data-mode="{{ $id }}">{{ $label }}</button>@endforeach</div>
                <div class="vtransform" role="group" aria-label="Canvas tools">
                    <button type="button" id="moveTool" aria-label="Move" aria-pressed="true" title="Move — drag a layer or selected group">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2v20M2 12h20M9 5l3-3 3 3M9 19l3 3 3-3M5 9l-3 3 3 3M19 9l3 3-3 3"/></svg>
                    </button>
                    <button type="button" id="resizeTool" aria-label="Resize" aria-pressed="false" title="Resize — drag a corner to scale proportionally">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20L20 4M12 4h8v8M4 12v8h8"/></svg>
                    </button>
                </div>
                <button id="nodes" disabled>Nodes</button><span id="dims"></span>
                <button id="minus" aria-label="Zoom out">−</button><button id="zoom">Fit</button><button id="plus" aria-label="Zoom in">＋</button>
            </div>
            <div id="stage">
                <div id="welcome">
                    <svg viewBox="0 0 420 265" aria-hidden="true">
                        <defs><linearGradient id="dawn" x2="0" y2="1"><stop stop-color="#7451e9"/><stop offset=".56" stop-color="#ff90a2"/><stop offset="1" stop-color="#ffc386"/></linearGradient></defs>
                        <rect x="50" y="27" width="320" height="212" rx="15" fill="url(#dawn)"/>
                        <circle cx="259" cy="117" r="48" fill="#fff0c9"/>
                        <path fill="#a056a8" d="M50 136Q103 91 170 136T317 146L370 118V195H50Z"/>
                        <path fill="#5737ac" d="M50 110Q129 137 179 167T370 141V207H50Z"/>
                        <path fill="#281866" d="M50 178C161 211 252 109 370 176V224Q370 239 355 239H65Q50 239 50 224Z"/>
                        <path stroke="#fff" fill="none" stroke-width="2" d="M50 178C161 211 252 109 370 176M195 121L370 176"/>
                        <circle cx="195" cy="121" r="5" fill="#fff"/><path fill="white" stroke="#7649ed" stroke-width="2" d="M44 172h12v12H44zM364 170h12v12h-12z"/>
                        <path fill="white" stroke="#271951" stroke-width="3" d="M310 153l13 38 7-13 15-5Z"/>
                        <path stroke="#fff" stroke-linecap="round" stroke-width="3" d="M111 65v19M101 74h20M143 94v9M139 98h8"/>
                    </svg>
                    <h2>Start with an idea</h2>
                    <p>Describe a scene, attach a reference, or draw your first shape. Every saved step stays editable.</p>
                    <button class="primary" id="start">＋ New project</button>
                    <button id="sample">Try sample</button> <button id="blank">Blank canvas</button>
                    @if($recent->isNotEmpty())
                    <section id="recent" hidden>
                        <h3>Recent projects</h3>
                        <div id="recentGrid">
                            @foreach($recent as $item)
                            <a href="{{ route('vector.index', ['project' => $item->id], false) }}" title="{{ $item->name }}">
                                @if($item->preview_id)
                                <img loading="lazy" alt="" src="{{ route('vector.index', [], false) }}/{{ $item->id }}/file/{{ $item->preview_id }}/png">
                                @else
                                <span class="emptyPreview">No artwork yet</span>
                                @endif
                                <strong>{{ $item->name }}</strong>
                            </a>
                            @endforeach
                        </div>
                    </section>
                    @endif
                </div>
                <div id="sheet" hidden></div>
            </div>
            <div class="vfoot"><span id="caption">Vector canvas</span><span id="projectCost" hidden></span><div id="downloads"></div></div>
        </section>
        <aside class="vpanel">
            <div class="vhead"><h2>Layers</h2><select id="add" aria-label="Add shape"><option value="">＋ Shape</option><option>Rectangle</option><option>Ellipse</option><option>Triangle</option><option>Path</option></select></div>
            <div id="layers"></div>
            <div id="props"></div>
            <div class="vactions"><button id="undo">Undo</button><button id="redo">Redo</button><button class="primary" id="save" disabled>Save version</button></div>
        </aside>
    </div>
    <dialog id="referenceDialog" aria-labelledby="referenceTitle">
        <div class="vrow">
            <h2 id="referenceTitle">Reference image</h2>
            <button type="button" id="referenceZoom">Actual size</button>
            <button type="button" id="referenceClose" autofocus>Close</button>
        </div>
        <div id="referenceView" tabindex="0">
            <img id="referenceFull" alt="">
            <span id="referenceError" role="status" hidden>Could not load this reference image.</span>
        </div>
    </dialog>
    <dialog id="reviewDialog" aria-labelledby="reviewTitle" aria-describedby="reviewWarning">
        <div class="vrow"><h2 id="reviewTitle">Review Python before running</h2><button id="later" autofocus>Review later</button></div>
        <div id="reviewInfo"></div>
        <p id="reviewWarning">The automatic check could not verify that this script only writes SVG to stdout. Approval gives this script the worker’s file and network access. Check imports, file operations and external requests before running.</p>
        <pre tabindex="0" aria-label="Python source"><code id="pythonSource"></code></pre>
        <div class="vrow"><span id="reviewError" role="alert"></span><button id="reject">Reject script</button><button id="approve" class="primary">Approve and run</button></div>
    </dialog>
    <dialog id="projectDialog"><form id="newForm"><h2>New vector project</h2><label>Project name<input id="projectName" required maxlength="120" placeholder="Untitled project" autofocus></label><div class="vrow"><button type="button" id="cancel">Cancel</button><button class="primary">Create project</button></div></form></dialog>
    <div id="notice" role="status" hidden></div>
</div>
@endsection
@section('scripts')
<script type="module" src="{{ asset('js/vector.js') }}?v={{ filemtime(public_path('js/vector.js')) }}"></script>
@endsection
