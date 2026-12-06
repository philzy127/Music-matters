const main = document.querySelector('main');
const audio = document.querySelector('audio');
const form = document.querySelector('#editor');
const editorTracks = document.querySelector('#tracks');
const playlist = document.querySelector('#playlist');
const title = document.querySelector('#current-title');
const artist = document.querySelector('#current-artist');
const clock = document.querySelector('#time');

document.querySelector('.popout')?.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const player = window.open('about:blank', '_blank', 'popup,width=640,height=780');
    if (!player) return;
    event.preventDefault();
    player.opener = null;
    player.location.replace(event.currentTarget.href);
});


function formatTime(seconds) {
    if (!Number.isFinite(seconds)) return '–:––';
    const minutes = Math.floor(seconds / 60);
    return minutes + ':' + String(Math.floor(seconds % 60)).padStart(2, '0');
}

function updateNowPlaying() {
    if (!audio) return;
    const rows = editorTracks ?? playlist;
    let active = null;
    let activeStart = -1;
    for (const row of rows.children) {
        const value = editorTracks ? row.querySelector('.start').value : row.dataset.start;
        const start = Number(value);
        if (value !== '' && start >= 0 && start <= audio.currentTime && start > activeStart) {
            active = row;
            activeStart = start;
        }
    }
    for (const row of rows.children) {
        if (row === active) row.setAttribute('aria-current', 'true');
        else row.removeAttribute('aria-current');
    }
    const trackTitle = active && (editorTracks ? active.querySelector('.title').value : active.querySelector('strong').textContent);
    const trackArtist = active && (editorTracks ? active.querySelector('.artist').value : active.querySelector('span').textContent);
    title.textContent = trackTitle || 'Awaiting a transition marker';
    artist.textContent = trackArtist || '';
    clock.textContent = formatTime(audio.currentTime) + ' / ' + formatTime(audio.duration);
}

if (audio) {
    for (const event of ['loadedmetadata', 'durationchange', 'seeking', 'seeked', 'timeupdate']) {
        audio.addEventListener(event, updateNowPlaying);
    }
    audio.addEventListener('error', () => {
        title.textContent = 'Recording unavailable';
        artist.textContent = '';
    });
    updateNowPlaying();
}

if (form) {
    const status = document.querySelector('#status');
    const submit = form.querySelector('button[type="submit"]');
    document.querySelector('#new-mix').addEventListener('click', () => {
        location.assign('?' + new URLSearchParams({id: 'mix-' + crypto.randomUUID()}) + '#editor');
    });
    document.querySelector('#add-track').addEventListener('click', () => {
        editorTracks.append(document.querySelector('#track-template').content.cloneNode(true));
        editorTracks.lastElementChild.querySelector('.artist').focus();
    });
    editorTracks.addEventListener('input', updateNowPlaying);
    editorTracks.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('li');
        switch (button.dataset.action) {
            case 'mark':
                if (audio?.readyState > 0) row.querySelector('.start').value = audio.currentTime.toFixed(3);
                break;
            case 'up':
                if (row.previousElementSibling) row.previousElementSibling.before(row);
                break;
            case 'down':
                if (row.nextElementSibling) row.nextElementSibling.after(row);
                break;
            case 'remove':
                row.remove();
                break;
        }
        if (row.isConnected) button.focus();
        updateNowPlaying();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const tracks = Array.from(editorTracks.children, row => {
            const start = row.querySelector('.start').value;
            return {
                artist: row.querySelector('.artist').value,
                title: row.querySelector('.title').value,
                start: start === '' ? null : Number(start)
            };
        });
        const body = new FormData(form);
        body.set('tracks', JSON.stringify(tracks));
        body.set('enabled', form.elements.enabled.checked ? '1' : '0');
        submit.disabled = true;
        status.textContent = 'Saving mix…';
        try {
            const query = new URLSearchParams({action: 'save', id: main.dataset.id});
            const response = await fetch('?' + query, {
                method: 'POST',
                headers: {'X-CSRF-Token': main.dataset.csrf},
                body
            });
            if (!response.ok) throw new Error(await response.text());
            location.assign('?' + new URLSearchParams({id: main.dataset.id, saved: '1'}));
        } catch (error) {
            status.textContent = error.message || 'Save failed.';
            submit.disabled = false;
        }
    });
}

const picker = document.querySelector('#public-mix-picker');
picker?.elements.id.addEventListener('change', () => picker.requestSubmit());
