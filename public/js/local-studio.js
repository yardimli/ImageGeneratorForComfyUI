const $ = (id) => document.getElementById(id);
const root = $('vs'),
    base = root.dataset.url,
    project = root.dataset.id,
    url = base + '/' + project;
const csrf = document.querySelector('meta[name=csrf-token]').content;
const el = (tag, text, cls) => {
    const node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (cls) node.className = cls;
    return node;
};
async function api(path, method = 'GET', body) {
    const form = body instanceof FormData;
    const response = await fetch(path, {
        method,
        headers: {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf,
            ...(!form && body ? { 'Content-Type': 'application/json' } : {}),
        },
        body: form ? body : JSON.stringify(body),
    });
    if (response.status === 204) return;
    const data = await response.json().catch(() => null);
    if (!response.ok || !data)
        throw new Error(
            Object.values(data?.errors || {})
                .flat()
                .join(' ') ||
                (response.status >= 500
                    ? 'Service unavailable. Check the connection and try again.'
                    : data?.message || 'Request failed.'),
        );
    return data;
}
function message(text = '') {
    const target = $('picker')?.open ? $('pickStatus') : $('message') || $('notice');
    target.hidden = !text;
    target.textContent = text;
}
function button(label, action, cls) {
    const node = el('button', label, cls);
    node.type = 'button';
    node.onclick = async () => {
        node.disabled = true;
        try {
            await action();
        } catch (e) {
            message(e.message);
        } finally {
            node.disabled = false;
        }
    };
    return node;
}
function dialog(rename) {
    $('projectTitle').textContent = rename ? 'Rename project' : 'New project';
    $('projectName').value = rename ? $('projects').selectedOptions[0].textContent : '';
    $('newForm').onsubmit = async (e) => {
        e.preventDefault();
        e.submitter.disabled = true;
        try {
            const saved = await api(rename ? url : base, rename ? 'PATCH' : 'POST', { name: $('projectName').value });
            location.href = base + '?project=' + saved.id;
        } catch (error) {
            $('nameError').textContent = error.message;
            e.submitter.disabled = false;
        }
    };
    $('projectDialog').showModal();
}
$('projects').onchange = (e) => (location.href = base + (e.target.value ? '?project=' + e.target.value : ''));
$('create').onclick = () => dialog(false);
if ($('start')) $('start').onclick = $('create').onclick;
root.querySelectorAll('[data-close]').forEach((b) => (b.onclick = () => b.closest('dialog').close()));

let catalog,
    assets = [],
    runs = [],
    videoBusy = false,
    mode = 'image',
    count = 1,
    refs = [],
    frames = {},
    picking,
    models = [];
let submitting = false,
    requestId,
    lastBody,
    revision = 0;
const engine = () => $('engine').value;
const spec = () => catalog?.[mode === 'image' ? 'models' : 'videos'][engine()];
const limit = () => (mode === 'video' ? spec()?.max_references || 0 : spec()?.edit ? 4 : 0);
const asset = (id) => assets.find((a) => a.id === Number(id));
const path = (id) => url + '/asset/' + id;
const finished = (r) => ['completed', 'failed', 'cancelled'].includes(r.status);
function media(a, player = false) {
    const video = a.kind === 'video';
    const item = el(video ? 'video' : 'img');
    if (video) {
        item.controls = true;
        item.preload = 'metadata';
    } else {
        item.alt = a.name;
        item.loading = player ? 'eager' : 'lazy';
    }
    if (!video && !player) {
        item.addEventListener('load', scheduleUsage, { once: true });
        item.src = path(a.id) + '/thumbnail?v=jpg';
    } else item.src = path(a.id);
    return item;
}
function promptValues() {
    return [...$('prompts').querySelectorAll('textarea')].map((t) => t.value);
}
function prompts(n, values = promptValues()) {
    count = n;
    $('prompts').replaceChildren();
    root.querySelectorAll('[data-count]').forEach((b) => b.classList.toggle('selected', Number(b.dataset.count) === n));
    $('promptCount').textContent = n + (n === 1 ? ' prompt' : ' prompts');
    for (let i = 0; i < n; i++) {
        const label = el('label'),
            row = el('div', '', 'vrow spread');
        row.append(el('span', mode === 'video' ? 'Video prompt' : 'Prompt ' + (i + 1)));
        const t = el('textarea');
        t.required = true;
        t.maxLength = 10000;
        t.rows = n === 1 ? 6 : 3;
        t.placeholder =
            mode === 'video'
                ? 'Describe movement, timing and camera direction…'
                : spec().edit
                  ? 'Describe the changes to the first image…'
                  : 'Describe the image you want to create…';
        t.value = values[i] || '';
        if (mode === 'image' && count < 4)
            row.append(button('Duplicate', () => prompts(count + 1, [...promptValues(), t.value])));
        label.append(row, t);
        $('prompts').append(label);
    }
    updateSubmit();
}
function updateSubmit() {
    const busy = mode === 'video' && videoBusy;
    $('submitRun').disabled = submitting || busy;
    $('submitRun').textContent = submitting
        ? 'Queueing…'
        : busy
          ? 'Video already in progress'
          : mode === 'video'
            ? 'Generate video'
            : 'Generate ' + count + (count === 1 ? ' image' : ' images');
}
function control(key, s, value) {
    const label = el('label', s.label);
    const input = el(s.type === 'select' ? 'select' : 'input');
    input.dataset.param = key;
    if (s.type === 'select') {
        for (const [id, text] of Object.entries(s.options)) input.add(new Option(text, id));
        input.value = value ?? s.default;
        if (input.selectedIndex < 0) input.selectedIndex = 0;
    } else if (s.type === 'boolean') {
        input.type = 'checkbox';
        input.checked = value ?? s.default;
    } else {
        Object.assign(input, {
            type: 'number',
            min: s.min,
            max: s.max,
            step: s.step ?? 1,
            value: value ?? s.default,
            required: true,
        });
    }
    if (mode === 'video' && key === 'aspect_ratio')
        input.onchange = () => {
            input.dataset.manual = '1';
            frameRatio();
        };
    label.append(input);
    $('params').append(label);
}
function params() {
    return Object.fromEntries(
        [...$('params').querySelectorAll('[data-param]')].map((i) => [
            i.dataset.param,
            i.type === 'checkbox'
                ? i.dataset.param === 'enhancer'
                    ? i.checked
                        ? 'on'
                        : 'off'
                    : i.checked
                : i.type === 'number'
                  ? i.valueAsNumber
                  : i.value,
        ]),
    );
}
function frameRatio(match = false) {
    if (mode !== 'video' || engine() !== 'fastvideo_h3') return;
    const select = $('params').querySelector('[data-param="aspect_ratio"]');
    const first = asset(frames.first);
    const last = asset(frames.last);
    const hints = ['One active video per account.'];
    if (select && first?.width && first.height) {
        const difference = (image, key) => {
            const [w, h] = key.split(':').map(Number);
            return Math.abs(Math.log((image.width * h) / (image.height * w)));
        };
        if (match && !select.dataset.manual) {
            const keys = [...select.options].map((option) => option.value);
            select.value = keys.sort((a, b) => difference(first, a) - difference(first, b))[0];
        }
        if (difference(first, select.value) > 0.03)
            hints.push('The first frame will stretch to ' + select.value + '.');
        if (last?.width && last.height && difference(last, select.value) > 0.03)
            hints.push('The last frame will be center-cropped.');
    }
    $('hint').textContent = hints.join(' ');
}
function changeModel(settings = {}) {
    const s = spec();
    $('params').replaceChildren();
    if (mode === 'image') {
        const select = (name, list, def) => ({
            label: name,
            type: 'select',
            options: Object.fromEntries(list.map((x) => [x, x])),
            default: def,
        });
        control(
            'resolution',
            select('Resolution', s.resolutions, s.defaultResolution || s.resolutions[0]),
            settings.resolution,
        );
        control(
            'aspect_ratio',
            select('Aspect ratio', s.edit ? ['Source', ...catalog.ratios] : catalog.ratios, s.edit ? 'Source' : '1:1'),
            settings.aspect_ratio,
        );
        control('enhancer', { label: 'Prompt enhancer', type: 'boolean' }, settings.enhancer !== 'off');
    } else for (const [k, v] of Object.entries(s.parameters)) control(k, v, settings[k]);
    refs = refs.slice(0, limit());
    $('hint').textContent =
        mode === 'video'
            ? 'One active video per account.'
            : s.edit
              ? 'The first image is edited. Selecting another ratio center-crops it.'
              : 'Text to image uses prompts only.';
    renderInputs(!settings.aspect_ratio);
    prompts(count);
}
function switchMode(next, id, settings, keep = false) {
    mode = next;
    if (!keep) {
        refs = [];
        frames = {};
    }
    count = 1;
    $('batch').hidden = mode === 'video';
    root.querySelectorAll('[data-mode]').forEach((b) => b.classList.toggle('selected', b.dataset.mode === mode));
    $('engine').replaceChildren();
    const group = mode === 'video' ? catalog.videos : catalog.models;
    for (const [key, m] of Object.entries(group))
        $('engine').add(new Option((m.name || m.label).replace('ComfyUI · ', ''), key));
    if (group[id]) $('engine').value = id;
    changeModel(settings);
}
function renderInputs(match = false) {
    frameRatio(match);
    $('frames').hidden = mode !== 'video';
    $('frames').replaceChildren();
    if (mode === 'video')
        for (const key of ['first', 'last']) {
            if (key === 'last' && !spec().supports_last_frame) continue;
            const box = el('div'),
                pick = button(key === 'first' ? 'First frame' : 'Last frame', () => picker(key));
            if (asset(frames[key])) {
                pick.prepend(media(asset(frames[key])));
                box.append(
                    pick,
                    button('Clear', () => {
                        delete frames[key];
                        renderInputs();
                    }),
                );
            } else box.append(pick);
            $('frames').append(box);
        }
    const add = button(limit() ? 'References · ' + refs.length + ' / ' + limit() : 'No additional references', () =>
        picker('refs'),
    );
    add.disabled = !limit();
    $('references').replaceChildren(add);
    refs.forEach((id, i) => {
        const row = el('div', '', 'ref');
        row.append(el('strong', String(i + 1)), media(asset(id)));
        const move = (delta) => {
            refs.splice(i + delta, 0, refs.splice(i, 1)[0]);
            renderInputs();
        };
        if (i) row.append(button('Earlier', () => move(-1)));
        if (i < refs.length - 1) row.append(button('Later', () => move(1)));
        row.append(
            button('Remove', () => {
                refs.splice(i, 1);
                renderInputs();
            }),
        );
        $('references').append(row);
    });
}
function picker(target) {
    picking = target;
    $('picker').showModal();
    $('sourceFilter').value = '';
    message();
    choices();
}
function choose(id) {
    if (picking === 'refs') {
        if (refs.includes(id)) refs = refs.filter((i) => i !== id);
        else if (refs.length < limit()) refs.push(id);
        else return message('The reference limit is ' + limit() + '.');
    } else {
        frames[picking] = id;
        $('picker').close();
    }
    renderInputs(picking === 'first');
    choices();
}
function choices() {
    $('pickTitle').textContent =
        picking === 'refs' ? 'Project images · ' + refs.length + ' / ' + limit() : 'Select ' + picking + ' frame';
    const grid = $('choices');
    grid.replaceChildren();
    for (const a of assets.filter(
        (a) => a.kind !== 'video' && (!$('sourceFilter').value || a.kind === $('sourceFilter').value),
    )) {
        const pos = picking === 'refs' ? refs.indexOf(a.id) : frames[picking] === a.id ? 0 : -1;
        const pick = button((pos >= 0 ? pos + 1 + ' · ' : '') + a.name, () => choose(a.id), pos >= 0 ? 'selected' : '');
        pick.prepend(media(a));
        const cell = el('div', '', 'choice');
        cell.append(
            pick,
            button('Preview', () =>
                preview(
                    a,
                    runs.find((r) => r.id === a.generation_id),
                ),
            ),
        );
        grid.append(cell);
    }
    if (!grid.childElementCount) grid.append(el('p', 'Upload a project image to get started.'));
}
async function resize(file) {
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) throw Error('Choose a PNG, JPEG or WebP file.');
    const bitmap = await createImageBitmap(file);
    try {
        const { width: w, height: h } = bitmap;
        const mp = mode === 'image' && spec()?.edit ? spec().inputMP : 4;
        const scale = Math.min(1, 2048 / Math.max(w, h), Math.sqrt((mp * 1048576) / (w * h)));
        if (scale === 1 && file.size <= 20 * 1048576) return file;
        const c = el('canvas');
        c.width = Math.max(1, Math.floor(w * scale));
        c.height = Math.max(1, Math.floor(h * scale));
        const ctx = c.getContext('2d');
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(bitmap, 0, 0, c.width, c.height);
        const blob = await new Promise((resolve) => c.toBlob(resolve, 'image/png'));
        return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.png', { type: 'image/png' });
    } finally {
        bitmap.close();
    }
}
async function upload(files) {
    const target = $('picker').open ? picking : null;
    if (target && files.length > (target === 'refs' ? limit() - refs.length : 1))
        return message('Select fewer files or remove a reference first.');
    try {
        for (const file of [...files]) {
            message('Uploading ' + file.name + '…');
            const data = new FormData();
            data.append('image', await resize(file));
            const a = await api(url + '/upload', 'POST', data);
            revision++;
            assets.unshift(a);
            if (target && $('picker').open && picking === target) choose(a.id);
        }
        message();
        await refresh();
        if ($('picker').open) choices();
    } catch (e) {
        message(e.message);
    } finally {
        $('files').value = '';
    }
}
function ratioLabel(width, height) {
    if (!width || !height) return '';
    let a = width,
        b = height;
    while (b) [a, b] = [b, a % b];
    return width / a + ':' + height / a;
}

// Match the image worker's aligned canvas while waiting for a result.
// Video workflows specify a pixel budget. Read the exact size from the MP4 when available.
function targetSize(r, source) {
    const p = r.parameters;
    const [w, h] =
        p.aspect_ratio === 'Source' ? [source?.width, source?.height] : (p.aspect_ratio || '').split(':').map(Number);
    if (!w || !h) return [];
    const aspect = Math.min(4, Math.max(0.25, w / h));
    if (p.megapixels) {
        const pixels = p.megapixels * 1024 ** 2;
        return [Math.round(Math.sqrt(pixels * aspect)), Math.round(Math.sqrt(pixels / aspect))];
    }
    const step = catalog?.models[r.engine]?.multiple;
    if (!step || !p.resolution) return [];
    if (p.resolution.endsWith('K')) {
        const edge = parseInt(p.resolution) * 1024;
        const short = Math.round((edge / step) * Math.min(aspect, 1 / aspect)) * step;
        return aspect >= 1 ? [edge, short] : [short, edge];
    }
    const budget = (parseFloat(p.resolution) * 1024 ** 2) / step ** 2;
    const idealHeight = Math.sqrt(budget / aspect);
    let best = Infinity,
        size = [];
    for (let x = 1; x <= Math.ceil(Math.sqrt(budget * aspect)) + 3; x++) {
        const end = Math.min(Math.floor(budget / x), Math.ceil(idealHeight) + 4);
        for (let y = Math.max(1, Math.floor(idealHeight) - 4); y <= end; y++) {
            const score = 2 * Math.log(x / y / aspect) ** 2 + (1 - (x * y) / budget) ** 2;
            if (score < best) {
                best = score;
                size = [x * step, y * step];
            }
        }
    }
    return size;
}

function generationInfo(a, r, video) {
    const info = el('dl', '', 'generation-info');
    const p = r?.parameters || {};
    const source = p.aspect_ratio === 'Source' ? asset(r.inputs.references[0]) : null;
    const add = (label, value) => {
        if (value == null || value === '') return;
        const field = el('div');
        field.append(el('dt', label), el('dd', value));
        info.append(field);
    };
    function populate() {
        info.replaceChildren();
        const actual = a?.width || video?.videoWidth;
        const [w, h] = actual ? [actual, a?.height || video.videoHeight] : r ? targetSize(r, source) : [];
        const ratio =
            p.aspect_ratio === 'Source'
                ? ['Source', ratioLabel(source?.width || w, source?.height || h)].filter(Boolean).join(' · ')
                : p.aspect_ratio || ratioLabel(w, h);
        if (r && a)
            add(
                'Model',
                catalog?.models[r.engine]?.name?.replace('ComfyUI · ', '') ||
                    catalog?.videos[r.engine]?.label ||
                    r.engine,
            );
        if (w && h) add(actual ? 'Resolution' : 'Estimated size', w + ' × ' + h + ' px');
        add('Aspect ratio', ratio);
        add('Preset', p.resolution || (p.megapixels ? p.megapixels + ' MP' : null));
        if (w && h && (actual || !p.megapixels))
            add(actual ? 'Pixel count' : 'Estimated pixels', Number(((w * h) / 1e6).toFixed(2)) + ' MP');
        if (r?.kind === 'image')
            add('Prompt enhancer', p.enhancer === 'on' ? 'On' : p.enhancer === 'off' ? 'Off' : 'Unknown');
        if (p.seconds) add('Duration', p.seconds + ' s');
        if (p.lightning != null) add('Fast mode', p.lightning ? 'On' : 'Off');
        if (r?.inputs?.references?.length) add('References', r.inputs.references.length);
        if (r?.seed != null && r.kind !== 'upscaled') add('Seed', r.seed);
    }
    populate();
    if (video && !video.videoWidth) video.addEventListener('loadedmetadata', populate, { once: true });
    return info;
}

function promptPanel(r) {
    const panel = el('details', '', 'generation-prompt');
    panel.dataset.run = r.id;
    panel.append(el('summary', 'Prompt'), el('div', r.prompt));
    return panel;
}
function appendDetails(container, a, r, video) {
    container.append(generationInfo(a, r, video));
    if (r?.kind === 'video') {
        const strip = el('div', '', 'vrow');
        for (const key of ['first', 'last']) {
            const id = r.inputs?.[key];
            if (!id) continue;
            const label = key === 'first' ? 'First frame' : 'Last frame';
            const image = asset(id);
            const tile = el('div', label + ' #' + id, 'ref');
            if (image) tile.prepend(media(image));
            else tile.append(el('small', 'Removed'));
            strip.append(tile);
        }
        container.append(strip);
    }
    if (r?.prompt) container.append(promptPanel(r));
}
function zoom(actual) {
    const viewport = $('large');
    viewport.classList.toggle('actual', actual);
    $('zoom').setAttribute('aria-pressed', String(actual));
    $('zoom').title = actual ? 'Fit image in dialog' : 'View at actual size';
    $('zoomLabel').textContent = actual ? 'Fit' : '100%';
    viewport.scrollTo(0, 0);
    $('preview').scrollTop = 0;
}
function preview(a, r) {
    $('zoom').hidden = a.kind === 'video';
    zoom(false);
    $('previewName').textContent = a.name;
    const item = media(a, true);
    $('large').replaceChildren(item);
    $('details').replaceChildren(el('small', new Date(a.created_at).toLocaleString()));
    appendDetails($('details'), a, r, a.kind === 'video' ? item : null);
    $('preview').showModal();
}
function reuse(r) {
    if (!catalog || !(catalog.models[r.engine] || catalog.videos[r.engine]))
        throw Error('The generation model is unavailable.');
    refs = r.inputs.references.filter((id) => asset(id));
    frames = { first: asset(r.inputs.first)?.id, last: asset(r.inputs.last)?.id };
    switchMode(r.kind, r.engine, r.parameters, true);
    $('seed').value = r.seed;
    prompts(1, [r.prompt]);
    $('compose').scrollIntoView({ block: 'nearest' });
    message(refs.length === r.inputs.references.length ? '' : 'Some references were deleted. Select replacements.');
}
async function task(path, body = {}) {
    await api(url + path, 'POST', body);
    await refresh();
}
function runCard(r, output) {
    const card = el('article'),
        row = el('div', '', 'vrow');
    const name = catalog?.models[r.engine]?.name || catalog?.videos[r.engine]?.label || r.engine;
    card.append(
        el('strong', name),
        el('small', '#' + r.id + ' · Batch ' + r.batch_id + ' · ' + new Date(r.created_at).toLocaleString()),
        el(
            'h2',
            r.status === 'paused'
                ? 'Transfer paused'
                : r.cancel_requested && !finished(r)
                  ? 'Cancelling…'
                  : r.status + (r.position ? ' · Queue #' + r.position : ''),
        ),
    );
    appendDetails(card, output, r);
    if (!finished(r)) {
        const progress = el('progress');
        progress.max = 100;
        if (r.progress) progress.value = r.progress;
        card.append(progress);
        if (r.status === 'paused') row.append(button('Resume', () => task('/run/' + r.id + '/resume')));
        if (r.kind !== 'upscaled' && !r.cancel_requested)
            row.append(button('Cancel', () => task('/run/' + r.id + '/cancel')));
    } else if (r.kind !== 'upscaled' && catalog) {
        if (r.status !== 'completed') row.append(button('Retry', () => task('/run/' + r.id + '/retry')));
        row.append(button('Reuse settings', () => reuse(r)));
    }
    if (r.error) card.append(el('p', r.error, 'danger'));
    card.append(row);
    return card;
}
function appendUpscales(card, { latest, versions }) {
    const hasLatest = versions[0]?.generation_id === latest.id;
    if (latest.status !== 'completed') {
        const state = el('div', '', 'vrow');
        state.setAttribute('role', 'status');
        const label = { running: 'Upscaling…', submitting: 'Submitting upscale…', paused: 'Upscale paused' };
        const status = label[latest.status] || 'Upscale ' + latest.status;
        state.append(el('strong', versions.length ? 'New version · ' + status : status));
        if (latest.status === 'paused') {
            state.append(button('Resume', () => task('/run/' + latest.id + '/resume')));
        } else if (!finished(latest)) {
            const progress = el('progress');
            progress.setAttribute('aria-label', 'Upscaling');
            progress.max = 100;
            if (latest.progress > 0) progress.value = latest.progress;
            state.append(progress);
        }
        card.append(state);
        if (latest.error) card.append(el('p', latest.error, 'danger'));
    }
    if (!versions.length) return;
    const previous = el('details');
    if (versions.length > 1) previous.append(el('summary', 'Previous upscales (' + (versions.length - 1) + ')'));
    versions.forEach((asset, index) => {
        const row = el('div', '', 'vrow');
        const open = el('a', index || !hasLatest ? 'Open previous upscale ↗' : 'Open upscaled ↗', 'ai');
        open.setAttribute('aria-label', 'Open ' + asset.name + ' in a new tab');
        open.href = path(asset.id);
        open.target = '_blank';
        open.rel = 'noopener';
        row.append(open, el('small', asset.width + ' × ' + asset.height));
        if (index || !hasLatest) row.append(el('small', new Date(asset.created_at).toLocaleString()));
        const more = el('details');
        more.append(el('summary', 'Upscale actions'));
        const actions = assetActions(asset, null);
        actions.prepend(button('Preview', () => preview(asset, null)));
        more.append(el('small', asset.name), actions);
        (index ? previous : card).append(row, more);
    });
    if (versions.length > 1) card.append(previous);
}
function result(a, r, upscale) {
    const card = el('article');
    const open = button('Preview', () => preview(a, r), 'thumb');
    const video = a.kind === 'video' ? media(a) : null;
    if (video) card.append(video);
    else {
        open.replaceChildren(media(a));
        card.append(open);
    }
    card.append(el('strong', a.name), el('small', new Date(a.created_at).toLocaleString()));
    if (upscale) appendUpscales(card, upscale);
    appendDetails(card, a, r, video);
    const row = assetActions(a, r, upscale);
    const secondary = el('details'),
        actions = el('div', '', 'vrow');
    secondary.append(el('summary', 'More actions'), actions);
    for (const child of [...row.children]) {
        if (!['Edit', 'Create video', 'Upscale', 'Download'].includes(child.textContent)) actions.append(child);
    }
    card.append(row);
    if (actions.childElementCount) card.append(secondary);
    return card;
}
function assetActions(a, r, upscale) {
    const row = el('div', '', 'vrow');
    const link = el('a', 'Download');
    link.href = path(a.id) + '?download=1';
    if (a.kind !== 'video' && catalog) {
        const edit = () => {
            if (mode !== 'image' || !spec().edit) {
                const id = engine().replace(/_t2i$/, '_edit');
                switchMode(
                    'image',
                    catalog.models[id]?.edit ? id : Object.keys(catalog.models).find((k) => catalog.models[k].edit),
                );
            }
        };
        row.append(
            button('Edit', () => {
                edit();
                refs = [a.id];
                renderInputs();
                prompts(1, ['']);
                $('prompts').querySelector('textarea').focus();
            }),
            button('Use reference', () => {
                edit();
                if (!refs.includes(a.id) && refs.length < limit()) refs.push(a.id);
                else message('Already selected or reference limit reached.');
                renderInputs();
            }),
            button('Create video', () => {
                switchMode('video');
                frames.first = a.id;
                renderInputs(true);
                prompts(1, ['']);
            }),
        );
    }
    if (a.kind === 'image' && (!upscale || finished(upscale.latest)))
        row.append(
            button(
                upscale?.versions.length ? 'Upscale again' : 'Upscale',
                async () => {
                    const prompt = upscale?.versions.length
                        ? 'This cover already has an upscale. Start another paid upscale on Replicate?'
                        : 'Upscale with your Gallery settings on Replicate? Provider charges may apply.';
                    if (confirm(prompt)) await task('/asset/' + a.id + '/upscale');
                },
                'ai',
            ),
        );
    if (r && r.kind !== 'upscaled' && catalog)
        row.append(
            button('Reuse settings', () => reuse(r)),
            button('Regenerate', async () => {
                if (!confirm('Queue a new render with a random seed?')) return;
                reuse(r);
                if (refs.length !== r.inputs.references.length || (r.inputs.last && !frames.last))
                    throw Error('Replace deleted references before regenerating.');
                $('seed').value = '';
                $('compose').requestSubmit();
            }),
            button('Copy prompt', async () => {
                await navigator.clipboard.writeText(r.prompt);
                message('Prompt copied.');
            }),
        );
    row.append(
        link,
        button(
            'Delete',
            async () => {
                if (!confirm('Remove this file from the project?')) return;
                await api(path(a.id), 'DELETE');
                refs = refs.filter((id) => id !== a.id);
                for (const k of Object.keys(frames)) if (frames[k] === a.id) delete frames[k];
                await refresh();
                if (catalog) renderInputs();
            },
            'danger',
        ),
    );
    return row;
}
function render() {
    const filter = $('filter').value,
        grid = el('div');
    grid.id = 'grid';
    const expanded = new Set(
        [...$('results').querySelectorAll('.generation-prompt[open]')].map((panel) => panel.dataset.run),
    );
    const outputs = new Map(assets.map((a) => [a.generation_id, a]));
    const byId = new Map(runs.map((r) => [r.id, r]));
    const covers = new Set(assets.filter((a) => a.kind === 'image').map((a) => a.id));
    const upscales = new Map();
    const linked = new Set();
    // Runs arrive newest first. Keep older outputs accessible if a later attempt fails.
    for (const r of runs) {
        if (r.kind === 'upscaled' && filter !== 'history') {
            const source = Number(r.inputs.source);
            if (!covers.has(source)) continue;
            if (!upscales.has(source)) upscales.set(source, { latest: r, versions: [] });
            const output = outputs.get(r.id);
            if (output) {
                upscales.get(source).versions.push(output);
                linked.add(output.id);
            }
            continue;
        }
        if (filter === 'history' || (r.status !== 'completed' && (!filter || filter === r.kind)))
            grid.append(runCard(r, outputs.get(r.id)));
    }
    for (const a of assets) {
        if (linked.has(a.id)) continue;
        const upscale = upscales.get(a.id);
        if (!filter || filter === a.kind || (filter === 'upscaled' && upscale))
            grid.append(result(a, byId.get(a.generation_id), upscale));
    }
    if (!grid.childElementCount) {
        const intro = el('div', '', 'intro');
        intro.append(
            el('small', 'LOCAL STUDIO'),
            el('h2', filter ? 'No matching results' : 'Your first render starts here'),
            el('p', 'Write a prompt or upload an image to use in this project.'),
            button('＋ Upload image', () => $('files').click(), 'primary'),
        );
        grid.append(intro);
        intro.style.gridColumn = '1 / -1';
    }
    for (const panel of grid.querySelectorAll('.generation-prompt')) panel.open = expanded.has(panel.dataset.run);
    $('results').replaceChildren(grid);
    $('archive').hidden = !assets.length;
    $('summary').textContent = assets.length + ' files · ' + runs.length + ' runs';
    $('storageState').textContent = videoBusy ? 'Video in progress' : '';
    $('queue').textContent =
        runs.filter((r) => !finished(r)).length +
        ' active · ' +
        runs.filter((r) => r.status === 'completed').length +
        ' completed · ' +
        runs.filter((r) => r.status === 'failed').length +
        ' failed';
    updateSubmit();
}
function space(bytes) {
    if (bytes == null) return 'unavailable';
    if (bytes > 0 && bytes < 0.01 * 1024 ** 2) return '<0.01 MB';
    const gb = bytes >= 1024 ** 3;
    return (
        (bytes / (gb ? 1024 ** 3 : 1024 ** 2)).toLocaleString(undefined, { maximumFractionDigits: 2 }) +
        (gb ? ' GB' : ' MB')
    );
}
let usageTimer,
    usageRequest = 0;
function scheduleUsage() {
    clearTimeout(usageTimer);
    const ticket = ++usageRequest;
    usageTimer = setTimeout(async () => {
        try {
            const usage = await api(url + '/usage');
            if (ticket === usageRequest)
                $('diskUsage').textContent =
                    'Project ' + space(usage.project_bytes) + ' · Disk free ' + space(usage.free_bytes);
        } catch {
            if (ticket === usageRequest) $('diskUsage').textContent = 'Storage unavailable';
        }
    }, 350);
}
async function refresh() {
    const ticket = ++revision;
    try {
        const data = await api(url);
        if (ticket !== revision) return;
        // A download can finish between the server's runs and assets queries.
        const saved = new Set(data.assets.filter((a) => a.kind === 'upscaled').map((a) => a.generation_id));
        for (const run of data.runs) {
            if (run.kind === 'upscaled' && saved.has(run.id)) {
                Object.assign(run, { status: 'completed', progress: 100, error: null });
            }
        }
        const same =
            JSON.stringify([runs, assets, videoBusy]) === JSON.stringify([data.runs, data.assets, data.videoBusy]);
        runs = data.runs;
        assets = data.assets;
        videoBusy = data.videoBusy;
        scheduleUsage();
        if (!same || !$('grid')) render();
    } catch (e) {
        message(e.message);
    }
}
async function generate(e) {
    e.preventDefault();
    if (submitting) return;
    const body = {
        engine: engine(),
        version: spec().version,
        parameters: params(),
        references: refs,
        prompts: promptValues(),
        seed: $('seed').value || null,
        ...(mode === 'video' ? frames : {}),
    };
    if (spec().edit && !refs.length) return message('Choose an edit source first.');
    if (mode === 'video' && !frames.first) return message('Select a first frame.');
    const json = JSON.stringify(body);
    if (lastBody !== json) {
        requestId = crypto.randomUUID();
        lastBody = json;
    }
    submitting = true;
    updateSubmit();
    message();
    try {
        await task('/generate', { ...body, request_id: requestId });
        lastBody = null;
        $('filter').value = '';
        render();
        $('results').scrollTop = 0;
    } catch (error) {
        message(error.message);
    } finally {
        submitting = false;
        updateSubmit();
    }
}
const selectedImages = () => [...new Set([frames.first, ...refs, frames.last].filter(Boolean))];
function vision() {
    $('includeRefs').disabled = !models.find((m) => m.id === $('llm').value)?.vision || !selectedImages().length;
    if ($('includeRefs').disabled) $('includeRefs').checked = false;
}
async function writer() {
    $('writeTitle').textContent = 'Write ' + count + ' ' + mode + ' prompt' + (count > 1 ? 's' : '');
    $('writer').showModal();
    $('populate').disabled = true;
    $('writeStatus').textContent = 'Loading models…';
    try {
        if (!models.length) {
            models = await api(base + '/models');
            $('llm').replaceChildren(...models.map((m) => new Option(m.name + (m.vision ? ' · Vision' : ''), m.id)));
            const last = localStorage.getItem('localStudioLLM');
            if (!models.length) {
                $('writeStatus').textContent = 'No prompt models with “latest” in their name are available.';
                return;
            }
            if (models.some((m) => m.id === last)) $('llm').value = last;
        }
        $('populate').disabled = false;
        vision();
        $('writeStatus').textContent = '';
    } catch (e) {
        $('writeStatus').textContent = e.message;
    }
}
async function write(e) {
    e.preventDefault();
    $('populate').disabled = true;
    $('writeStatus').textContent = 'Drafting prompts…';
    try {
        const model = $('llm').value;
        localStorage.setItem('localStudioLLM', model);
        const data = await api(url + '/prompts', 'POST', {
            model,
            count,
            kind: mode,
            instructions: $('instructions').value,
            settings: $('includeSettings').checked ? JSON.stringify({ engine: engine(), ...params() }) : null,
            references: $('includeRefs').checked ? selectedImages() : [],
        });
        if ($('writer').open) {
            prompts(count, data.prompts);
            $('writer').close();
        }
    } catch (error) {
        $('writeStatus').textContent = error.message;
    } finally {
        $('populate').disabled = false;
    }
}
async function init() {
    $('rename').onclick = () => dialog(true);
    $('deleteProject').onclick = async () => {
        if (confirm('Delete this project, its files and all generation history?')) {
            try {
                await api(url, 'DELETE');
                location.href = base;
            } catch (e) {
                message(e.message);
            }
        }
    };
    $('filter').onchange = render;
    $('refresh').onclick = refresh;
    $('upload').onclick = $('pickUpload').onclick = () => $('files').click();
    $('files').onchange = (e) => upload(e.target.files);
    $('sourceFilter').onchange = choices;
    $('zoom').onclick = () => zoom(!$('large').classList.contains('actual'));
    $('preview').onclose = () => $('large').replaceChildren();
    document.addEventListener('paste', (e) => {
        if (e.clipboardData.files.length && !$('writer').open) {
            e.preventDefault();
            upload(e.clipboardData.files);
        }
    });
    for (const area of [root, $('picker')]) {
        area.ondragover = (e) => e.preventDefault();
        area.ondrop = (e) => {
            e.preventDefault();
            e.stopPropagation();
            upload(e.dataTransfer.files);
        };
    }
    $('paste').onclick = async () => {
        try {
            const items = await navigator.clipboard.read(),
                files = [];
            for (const item of items) {
                const type = item.types.find((t) => t.startsWith('image/'));
                if (type) files.push(new File([await item.getType(type)], 'clipboard.png', { type }));
            }
            if (!files.length) return message('No image on clipboard.');
            await upload(files);
        } catch {
            message('Paste with Ctrl+V or ⌘V.');
        }
    };
    $('compose').onsubmit = generate;
    $('assist').onclick = writer;
    $('llm').onchange = vision;
    $('write').onsubmit = write;
    $('engine').onchange = () => changeModel();
    root.querySelectorAll('[data-count]').forEach((b) => (b.onclick = () => prompts(Number(b.dataset.count))));
    root.querySelectorAll('[data-mode]').forEach(
        (b) =>
            (b.onclick = () => {
                if (catalog && b.dataset.mode !== mode) switchMode(b.dataset.mode);
            }),
    );
    await refresh();
    try {
        catalog = await api(base + '/catalog');
        switchMode('image');
        $('controls').disabled = false;
        render();
        const last = runs.find((r) => r.kind !== 'upscaled' && (catalog.models[r.engine] || catalog.videos[r.engine]));
        if (last) {
            reuse(last);
            $('seed').value = '';
            const batch = runs
                .filter((r) => r.batch_id === last.batch_id)
                .reverse()
                .slice(0, last.kind === 'video' ? 1 : 4);
            prompts(
                batch.length,
                batch.map((r) => r.prompt),
            );
        }
    } catch (e) {
        message('Model catalog unavailable. ' + e.message);
    }
    setInterval(() => {
        if (!document.hidden && (videoBusy || runs.some((r) => !finished(r)))) refresh();
    }, 6000);
}
if (project) init();
