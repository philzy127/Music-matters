(() => {
    if (location.hostname !== 'staging.music-matters.me') return;

    const key = 'mix-lounge-player';
    const endpoint = '/dj-desk/mix-lounge.php';
    const links = document.querySelectorAll('[data-mix-listen]');
    let panel;
    let audio;
    let opener;
    let pending;
    let expanded;
    let selectedId;
    let styles;

    function readState() {
        try {
            return JSON.parse(sessionStorage.getItem(key));
        } catch {
            return null;
        }
    }

    function storeState(state) {
        try {
            if (state) sessionStorage.setItem(key, JSON.stringify(state));
            else sessionStorage.removeItem(key);
        } catch {
            // The player can still run when browser storage is unavailable.
        }
    }

    function save() {
        if (!audio) return;
        storeState({
            id: selectedId,
            time: pending?.time ?? audio.currentTime,
            playing: pending?.playing ?? (!audio.paused && !audio.ended),
            volume: audio.volume,
            muted: audio.muted,
            expanded
        });
    }

    function close() {
        storeState(null);
        const focusTarget = opener;
        remove();
        if (focusTarget?.isConnected) focusTarget.focus({preventScroll: true});
    }

    function remove() {
        if (!panel) return;
        const previousAudio = audio;
        audio = null;
        pending = null;
        previousAudio.pause();
        previousAudio.removeAttribute('src');
        previousAudio.load();
        panel.remove();
        panel = null;
        for (const link of links) link.setAttribute('aria-expanded', 'false');
    }

    function show(state = {}, focus = false) {
        if (panel) {
            if (focus) panel.querySelector('.mix-mini-expand').focus({preventScroll: true});
            return;
        }
        if (!styles) {
            styles = document.createElement('link');
            styles.rel = 'stylesheet';
            styles.href = '/mix-lounge-mini.css?v=3';
            document.head.append(styles);
        }
        const widget = document.createElement('section');
        widget.className = 'mix-mini';
        widget.id = 'mix-lounge-mini';
        widget.setAttribute('aria-label', 'Mix Lounge player');
        widget.innerHTML = `
            <div class="mix-mini-bar">
                <strong>Mix Lounge</strong>
                <button type="button" class="mix-mini-expand" aria-expanded="false" aria-controls="mix-mini-playlist">Expand</button>
                <button type="button" class="mix-mini-close" aria-label="Close Mix Lounge">×</button>
            </div>
            <div class="mix-mini-hero">
                <p>DJ JESSE B · MUSIC MATTERS</p>
                <h2>The Mix Lounge</h2>
            </div>
            <div class="mix-mini-body">
                <img class="mix-mini-cover" hidden alt="">
                <label class="mix-mini-picker" hidden>Choose a mix <select aria-label="Choose a mix"></select></label>
                <h3 hidden></h3>
                <p class="mix-mini-description" hidden></p>
                <p class="mix-mini-current"><strong></strong><span></span></p>
                <audio hidden controls preload="metadata" aria-label="Mix playback"></audio>
                <p class="mix-mini-status" role="status" hidden></p>
                <ol id="mix-mini-playlist" class="mix-mini-playlist"></ol>
            </div>`;
        panel = widget;
        const media = widget.querySelector('audio');
        audio = media;
        expanded = Boolean(state.expanded);
        const nowTitle = widget.querySelector('.mix-mini-current strong');
        const nowArtist = widget.querySelector('.mix-mini-current span');
        const status = widget.querySelector('.mix-mini-status');
        const expand = widget.querySelector('.mix-mini-expand');
        const playlist = widget.querySelector('.mix-mini-playlist');
        const picker = widget.querySelector('.mix-mini-picker');
        const select = picker.querySelector('select');
        const heading = widget.querySelector('h3');
        const description = widget.querySelector('.mix-mini-description');
        const cover = widget.querySelector('.mix-mini-cover');
        let tracks = [];
        let request = 0;
        selectedId = state.id ?? 'dance-mix-1';
        media.volume = Number.isFinite(state.volume) ? Math.min(1, Math.max(0, state.volume)) : 1;
        media.muted = Boolean(state.muted);
        pending = {time: Number.isFinite(state.time) ? Math.max(0, state.time) : 0, playing: Boolean(state.playing)};

        function setExpanded() {
            widget.classList.toggle('mix-mini-expanded', expanded);
            expand.textContent = expanded ? 'Collapse' : 'Expand';
            expand.setAttribute('aria-expanded', String(expanded));
            save();
        }

        function syncTracks() {
            let active = -1;
            for (const [index, track] of tracks.entries()) {
                if (typeof track.start === 'number' && track.start <= media.currentTime) active = index;
            }
            const track = tracks[active];
            nowTitle.textContent = track?.title ?? (tracks.length ? 'Awaiting a transition marker' : '');
            nowArtist.textContent = track?.artist ?? '';
            for (const [index, row] of Array.from(playlist.children).entries()) {
                if (index === active) row.setAttribute('aria-current', 'true');
                else row.removeAttribute('aria-current');
            }
        }

        media.addEventListener('loadedmetadata', () => {
            if (audio !== media || !pending) return;
            const restore = pending;
            media.currentTime = Math.min(restore.time, media.duration);
            pending = null;
            syncTracks();
            const currentRequest = request;
            if (restore.playing) {
                media.play().catch(() => {
                    if (audio !== media || request !== currentRequest || !media.paused) return;
                    status.textContent = 'Press Play to resume.';
                    status.hidden = false;
                    save();
                });
            }
        });
        media.addEventListener('timeupdate', syncTracks);
        media.addEventListener('seeked', syncTracks);
        media.addEventListener('error', () => {
            if (audio !== media) return;
            status.textContent = 'This mix is unavailable.';
            status.hidden = false;
        });
        media.addEventListener('playing', () => { status.hidden = true; });
        expand.addEventListener('click', () => { expanded = !expanded; setExpanded(); });
        widget.querySelector('.mix-mini-close').addEventListener('click', close);
        widget.addEventListener('keydown', event => {
            if (event.key === 'Escape') { event.stopPropagation(); close(); }
        });
        document.body.append(widget);
        for (const link of links) link.setAttribute('aria-expanded', 'true');
        setExpanded();
        syncTracks();
        if (focus) expand.focus({preventScroll: true});

        function loadMix(id, restore) {
            const currentRequest = ++request;
            selectedId = id;
            pending = restore;
            const mixUrl = endpoint + '?' + new URLSearchParams({id});
            heading.textContent = select.selectedOptions[0]?.textContent ?? '';
            heading.hidden = false;
            cover.hidden = true;
            cover.removeAttribute('src');
            description.hidden = true;
            status.hidden = true;
            tracks = [];
            playlist.replaceChildren();
            syncTracks();
            media.hidden = false;
            media.src = mixUrl + '&action=audio';
            save();

            fetch(mixUrl + '&action=metadata').then(response => {
                if (!response.ok) throw new Error('Mix unavailable');
                return response.json();
            }).then(mix => {
                if (panel !== widget || request !== currentRequest) return;
                heading.textContent = mix.title;
                description.textContent = mix.description ?? '';
                description.hidden = !mix.description;
                if (mix.cover) {
                    cover.src = mixUrl + '&action=cover';
                    cover.hidden = false;
                }
                tracks = mix.tracks;
                for (const track of tracks) {
                    const row = document.createElement('li');
                    const title = document.createElement('strong');
                    const artist = document.createElement('span');
                    title.textContent = track.title;
                    artist.textContent = track.artist;
                    row.append(title, artist);
                    playlist.append(row);
                }
                syncTracks();
            }).catch(() => {
                if (panel !== widget || request !== currentRequest) return;
                status.textContent = 'Track details are unavailable.';
                status.hidden = false;
            });
        }

        select.addEventListener('change', () => {
            loadMix(select.value, {time: 0, playing: pending?.playing ?? (!media.paused && !media.ended)});
        });

        fetch(endpoint + '?action=library').then(response => {
            if (!response.ok) throw new Error('Library unavailable');
            return response.json();
        }).then(library => {
            if (panel !== widget) return;
            if (!library.length) {
                status.textContent = 'No mixes are available.';
                status.hidden = false;
                return;
            }
            for (const mix of library) {
                select.add(new Option(mix.title, mix.id));
            }
            const savedMix = library.some(mix => mix.id === selectedId);
            select.value = savedMix ? selectedId : library[0].id;
            picker.hidden = false;
            loadMix(select.value, savedMix ? pending : {time: 0, playing: false});
        }).catch(() => {
            if (panel !== widget) return;
            status.textContent = 'The mix library is unavailable.';
            status.hidden = false;
        });
    }

    for (const link of links) {
        link.hidden = false;
        link.setAttribute('aria-controls', 'mix-lounge-mini');
        link.setAttribute('aria-expanded', 'false');
        link.addEventListener('click', event => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            opener = link;
            show({}, true);
        });
    }

    addEventListener('pagehide', () => {
        save();
        remove();
    });
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        const saved = readState();
        if (saved) show(saved);
    });

    const navigation = performance.getEntriesByType('navigation')[0];
    const fromSite = document.referrer && new URL(document.referrer).origin === location.origin;
    if (!fromSite && navigation?.type === 'navigate') storeState(null);
    const saved = readState();
    if (saved) show(saved);
})();
