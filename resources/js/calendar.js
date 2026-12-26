import { Calendar } from '@fullcalendar/core';
import dayGridPlugin from '@fullcalendar/daygrid';
import timeGridPlugin from '@fullcalendar/timegrid';
import listPlugin from '@fullcalendar/list';
import interactionPlugin from '@fullcalendar/interaction';
import itLocale from '@fullcalendar/core/locales/it';

const el = document.getElementById('calendar');

if (el) {
    const NARROW = 640;
    const isNarrow = () => window.innerWidth < NARROW;
    let wasNarrow = isNarrow();

    // ---- Posizione nell'indirizzo (?mode=&date=), così un refresh non riporta a oggi in Agenda ----
    const MODES = { agenda: 'listWeek', mese: 'dayGridMonth', settimana: 'timeGridWeek' };
    const DEFAULT_VIEW = 'listWeek';
    const params = new URLSearchParams(window.location.search);
    const initialView = Object.hasOwn(MODES, params.get('mode') ?? '') ? MODES[params.get('mode')] : DEFAULT_VIEW;
    const requestedDate = params.get('date') ?? '';
    const initialDate = /^\d{4}-\d{2}-\d{2}$/.test(requestedDate) && !Number.isNaN(Date.parse(requestedDate))
        ? requestedDate
        : null;

    // Data locale: toISOString() userebbe UTC e in Italia darebbe il giorno prima
    const ymd = (d) =>
        `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

    const calendar = new Calendar(el, {
        plugins: [dayGridPlugin, timeGridPlugin, listPlugin, interactionPlugin],
        locale: itLocale,
        firstDay: 1,
        // 'listWeek' = vista "Agenda" (etichetta italiana di FullCalendar): è quella predefinita su ogni schermo
        initialView,
        ...(initialDate && { initialDate }),
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: 'listWeek,dayGridMonth,timeGridWeek',
        },
        height: 'auto',
        eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
        events: {
            url: el.dataset.eventsUrl,
            extraParams: () => ({ filter: el.dataset.filter || 'all' }),
        },
        eventClick: (info) => {
            info.jsEvent.preventDefault();
            // Utenti loggati: direttamente la pagina di dettaglio. Gli ospiti non possono aprirla
            // (richiede il login), quindi per loro resta il modale con le informazioni pubbliche.
            const url = info.event.extendedProps.url;
            if (url) {
                window.location.href = url;
            } else {
                openEventModal(info.event);
            }
        },
        datesSet: (info) => {
            savePosition(info.view);
            loadAvailability(info);
        },
        // Passando da largo a stretto si torna all'agenda. Su uno schermo già stretto un resize (es. la barra
        // del browser mobile che si nasconde) non deve annullare la vista scelta.
        windowResize: () => {
            const narrow = isNarrow();
            if (narrow && !wasNarrow && calendar.view.type !== DEFAULT_VIEW) calendar.changeView(DEFAULT_VIEW);
            wasNarrow = narrow;
        },
    });

    // Aggiorna l'indirizzo (senza nuove voci in cronologia) e i link che devono conservare la posizione.
    // La data non viene scritta se il periodo mostrato contiene oggi: un preferito continua a seguire oggi.
    function savePosition(view) {
        const mode = Object.keys(MODES).find((key) => MODES[key] === view.type);
        const now = new Date();
        const showsToday = now >= view.currentStart && now < view.currentEnd;
        const date = showsToday ? null : ymd(calendar.getDate());

        const withPosition = (href) => {
            const url = new URL(href, window.location.href);
            if (view.type === DEFAULT_VIEW) url.searchParams.delete('mode');
            else url.searchParams.set('mode', mode);
            if (date) url.searchParams.set('date', date);
            else url.searchParams.delete('date');
            return url;
        };

        window.history.replaceState(window.history.state, '', withPosition(window.location.href));
        document.querySelectorAll('a[data-keep-position]').forEach((a) => {
            a.href = withPosition(a.href).toString();
        });
    }

    // ---- Capienza / assemblee per giorno ----
    let availabilityToken = 0;

    async function loadAvailability(info) {
        const token = ++availabilityToken;
        const start = ymd(info.start);
        // `end` di FullCalendar è esclusivo
        const endDate = new Date(info.end);
        endDate.setDate(endDate.getDate() - 1);
        const end = ymd(endDate);

        // La vista elenco non ha celle giornaliere
        if (info.view.type === 'listWeek') return;

        try {
            const res = await fetch(`${el.dataset.availabilityUrl}?start=${start}&end=${end}`, {
                headers: { Accept: 'application/json' },
            });
            if (!res.ok || token !== availabilityToken) return;
            const days = await res.json();
            applyAvailability(days);
        } catch (e) {
            // la disponibilità è solo un'informazione in più: in caso di errore il calendario resta utilizzabile
        }
    }

    function applyAvailability(days) {
        el.querySelectorAll('.fc-day-capacity').forEach((n) => n.remove());
        el.querySelectorAll('.has-assembly').forEach((n) => n.classList.remove('has-assembly'));

        days.forEach((d) => {
            const cell = el.querySelector(`[data-date="${d.date}"].fc-daygrid-day, [data-date="${d.date}"].fc-timegrid-col`);
            if (!cell) return;

            if (d.has_assembly) cell.classList.add('has-assembly');

            if (d.capacity > 0) {
                const frame = cell.querySelector('.fc-daygrid-day-frame') || cell;
                const badge = document.createElement('span');
                badge.className = 'fc-day-capacity';
                if (d.over_capacity) badge.classList.add('is-over');
                else if (d.free === 0) badge.classList.add('is-full');

                const full = d.over_capacity ? 'sovraffollato' : d.free === 0 ? 'pieno' : '';
                badge.textContent = `${d.occupied}/${d.capacity}` + (full ? ` ${full === 'pieno' ? 'Pieno' : '!'}` : '');
                const label = `${d.occupied} posti occupati su ${d.capacity}` + (full ? ` (${full})` : '');
                badge.title = label;
                badge.setAttribute('aria-label', label);
                frame.appendChild(badge);
            }
        });
    }

    // ---- Modale di dettaglio (solo textContent: mai innerHTML con dati utente) ----
    const modal = document.getElementById('eventModal');

    function openEventModal(ev) {
        if (!modal) return;
        const p = ev.extendedProps;
        const fmt = new Intl.DateTimeFormat('it-IT', { weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' });
        const tfmt = new Intl.DateTimeFormat('it-IT', { hour: '2-digit', minute: '2-digit', hour12: false });

        document.getElementById('eventModalBadge').textContent = p.typeLabel + (p.swapPending ? ' · 🔁 scambio richiesto' : '');
        document.getElementById('eventModalTitle').textContent = ev.title;
        document.getElementById('eventModalWhen').textContent =
            fmt.format(ev.start) + ' · ' + tfmt.format(ev.start) + (ev.end ? ' – ' + tfmt.format(ev.end) : '');
        document.getElementById('eventModalGroup').textContent = p.group ? '👥 ' + p.group : '';
        document.getElementById('eventModalDesc').textContent = p.description || '';

        const details = document.getElementById('eventModalDetails');
        const edit = document.getElementById('eventModalEdit');
        details.classList.toggle('hidden', !p.url);
        if (p.url) details.href = p.url;
        edit.classList.toggle('hidden', !p.editUrl);
        if (p.editUrl) edit.href = p.editUrl;

        modal.classList.remove('hidden');
    }

    function closeEventModal() {
        if (modal) modal.classList.add('hidden');
    }

    if (modal) {
        document.getElementById('eventModalClose').addEventListener('click', closeEventModal);
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeEventModal();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeEventModal();
        });
    }

    // IMPORTANTE: render() va chiamato per ultimo. Scatena subito `datesSet` -> loadAvailability, che usa
    // `availabilityToken` (let) e `modal` (const): se fossero dichiarati dopo render() si avrebbe
    // "ReferenceError: Cannot access ... before initialization" (zona morta temporale).
    calendar.render();
}
