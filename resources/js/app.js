import Alpine from 'alpinejs';
import { Chart, BarController, BarElement, LineController, LineElement, PointElement, DoughnutController, ArcElement, CategoryScale, LinearScale, Tooltip, Legend, Filler } from 'chart.js';
import { createIcons, LayoutDashboard, CalendarRange, BookOpen, ConciergeBell, Users, BedDouble, Brush, Wrench, Utensils, ChefHat, Package, ShoppingCart, Landmark, Receipt, Wallet, FileText, UserRound, BadgeDollarSign, MessageSquare, Settings, Plug, CreditCard, LifeBuoy, ShieldCheck, ChartColumn, Bell, Menu, Plus, Search, X, LogOut, QrCode, Star, Tags, Coins, ChevronDown, Building2, Megaphone, Server, Sun, Moon, PanelLeft, Trash2, Download, Phone, Plane, Shirt, Clock, Bath, Bus } from 'lucide';

const icons = { LayoutDashboard, CalendarRange, BookOpen, ConciergeBell, Users, BedDouble, Brush, Wrench, Utensils, ChefHat, Package, ShoppingCart, Landmark, Receipt, Wallet, FileText, UserRound, BadgeDollarSign, MessageSquare, Settings, Plug, CreditCard, LifeBuoy, ShieldCheck, ChartColumn, Bell, Menu, Plus, Search, X, LogOut, QrCode, Star, Tags, Coins, ChevronDown, Building2, Megaphone, Server, Sun, Moon, PanelLeft, Trash2, Download, Phone, Plane, Shirt, Clock, Bath, Bus };
const paint = () => createIcons({ icons, attrs: { 'stroke-width': 1.75, 'aria-hidden': 'true' } });

Chart.register(BarController, BarElement, LineController, LineElement, PointElement, DoughnutController, ArcElement, CategoryScale, LinearScale, Tooltip, Legend, Filler);
const css = (v) => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
const palette = () => document.documentElement.classList.contains('dark') ? ['#4fb39c', '#e0a458', '#7fa8de', '#d98a8a', '#b7a1d9', '#9db06a'] : ['#0f6b59', '#c17a1a', '#3a6ea5', '#b04a45', '#7a62a8', '#6d7f33'];

/** <canvas data-chart='{"type":"line","labels":[],"series":[{"name":"","data":[]}],"unit":"%"}'> */
function charts() {
    document.querySelectorAll('canvas[data-chart]').forEach((c) => {
        if (c._chart) return;
        const d = JSON.parse(c.dataset.chart), pal = palette(), round = d.type === 'doughnut';
        Chart.defaults.font.family = "'Figtree Variable', sans-serif";
        Chart.defaults.color = css('--muted');
        c._chart = new Chart(c, {
            type: d.type,
            data: { labels: d.labels, datasets: d.series.map((s, i) => ({ label: s.name, data: s.data, backgroundColor: round ? pal : d.type === 'line' ? pal[i] + '22' : pal[i], borderColor: round ? css('--surface') : pal[i], borderWidth: d.type === 'bar' ? 0 : 2, borderRadius: d.type === 'bar' ? 4 : 0, maxBarThickness: 28, fill: d.type === 'line' && i === 0, tension: 0.25, pointRadius: 0, pointHitRadius: 12, borderDash: s.dash ? [5, 4] : [] })) },
            options: {
                responsive: true, maintainAspectRatio: false, animation: false, interaction: round ? undefined : { mode: 'index', intersect: false }, cutout: round ? '62%' : undefined,
                plugins: { legend: { display: round || d.series.length > 1, position: round ? 'right' : 'top', align: 'start', labels: { boxWidth: 10, boxHeight: 10 } }, tooltip: { callbacks: { label: (x) => ` ${x.dataset.label || x.label}: ${money(round ? x.parsed : x.parsed.y)}${d.unit || ''}` } } },
                scales: round ? {} : { x: { grid: { display: false }, ticks: { maxTicksLimit: 8, maxRotation: 0 } }, y: { beginAtZero: true, max: d.max, border: { display: false }, grid: { color: css('--line') }, ticks: { maxTicksLimit: 5, callback: (v) => Intl.NumberFormat('en', { notation: 'compact' }).format(v) + (d.unit || '') } } },
            },
        });
    });
}

/**
 * Money boxes (data-money) show 1,250,000 while typing and send 1250000. Boxes with data-empty fill themselves in when left empty.
 * num() reads a box, money() writes a number the same way.
 */
const [T, D] = [...(document.querySelector('meta[name=number-format]')?.content || ',.')];
const plain = (s, minus = true, decimals = 4) => {
    s = String(s ?? '').split(T).join('').replace(D, '.').replace(/[^0-9.-]/g, '');
    const neg = minus && s.startsWith('-'); s = s.replace(/-/g, '');
    const i = s.indexOf('.');
    if (i >= 0) s = s.slice(0, i + 1) + s.slice(i + 1).replace(/\./g, '').slice(0, decimals);
    return (neg ? '-' : '') + s.replace(/^0+(?=\d)/, '').replace(/^\./, '0.');
};
const pretty = (p) => { const [a, b] = p.split('.'); return a.replace(/\B(?=(\d{3})+(?!\d))/g, T) + (b === undefined ? '' : D + b); };
window.num = (v) => typeof v === 'number' ? v : Number(plain(v)) || 0;
window.money = (v) => { const n = Number(v) || 0; return pretty(Number.isInteger(n) ? String(n) : n.toFixed(2)); };
const read = (el, s = el.value) => plain(s, 'minus' in el.dataset, Number(el.dataset.decimals || 4));
const change = (el, v) => { el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); };
const fill = (el) => { if (el.dataset?.empty && el.value === '' && !el.validity.badInput && !el.disabled) change(el, el.hasAttribute('data-money') ? pretty(el.dataset.empty) : el.dataset.empty); };
const check = (el) => el.setCustomValidity('above' in el.dataset && el.value !== '' && ('minus' in el.dataset ? num(el.value) === 0 : num(el.value) <= 0) ? 'Enter an amount above zero.' : '');
document.addEventListener('input', (e) => {
    const el = e.target;
    if (!el.matches?.('[data-money]')) return;
    const at = el.selectionStart ?? el.value.length, before = read(el, el.value.slice(0, at)).length, v = pretty(read(el));
    if (v !== el.value) {
        el.value = v;
        let i = 0, n = 0;
        while (i < v.length && n < before) { if (v[i] !== T) n++; i++; }
        if (document.activeElement === el) el.setSelectionRange(i, i);
    }
    check(el);
}, true); // before Alpine reads the box
document.addEventListener('focusin', (e) => { if (e.target.matches?.('[data-empty], [data-money]') && num(e.target.value) === 0) e.target.select(); });
document.addEventListener('focusout', (e) => { if (e.target.matches?.('[data-empty]')) fill(e.target); });
// Before the browser checks a form. Pressing Enter also arrives here as a click on the button.
document.addEventListener('click', (e) => { const f = e.target.closest?.('button, input[type=submit]')?.form; if (f) f.querySelectorAll('[data-empty], [data-above]').forEach((el) => { fill(el); check(el); }); }, true);
document.addEventListener('formdata', (e) => e.target.querySelectorAll('[data-money][name]').forEach((el) => { if (e.formData.has(el.name)) e.formData.set(el.name, read(el).replace(/\.$/, '')); }));

window.uid = () => crypto.randomUUID?.() ?? Date.now().toString(36) + Math.random().toString(36).slice(2);
window.send = async (url, data, method = 'POST') => {
    const r = await fetch(url, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(data) });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.errors ? Object.values(j.errors).flat()[0] : j.message || 'Something went wrong. Please try again.');
    return j;
};
window.toast = (message, bad = false) => window.dispatchEvent(new CustomEvent('toast', { detail: { message, bad } }));

Alpine.data('bell', (url) => ({
    items: [], total: 0, open: false, seen: null,
    init() { this.load(); setInterval(() => document.visibilityState === 'visible' && this.load(), 20000); },
    async load() {
        try {
            const r = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const j = await r.json();
            if (this.seen !== null && j.total > this.seen) toast('New work is waiting.');
            this.seen = this.total = j.total; this.items = j.items;
        } catch { /* offline: try again on the next tick */ }
    },
}));

Alpine.data('rack', () => ({
    drag: null, over: null,
    async drop(room, date) {
        this.over = null;
        const d = this.drag; this.drag = null;
        if (!d) return;
        const body = { room_id: room };
        if (!d.house && date) { const x = new Date(date + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() - d.offset); body.arrival = d.tray ? d.arrival : x.toISOString().slice(0, 10); }
        try { const r = await send(d.url, body); sessionStorage.setItem('flash', r.message); location.reload(); } catch (e) { toast(e.message, true); }
    },
}));

Alpine.data('booking', (cfg) => ({
    ...cfg, lines: [{ room_type_id: cfg.type || '', room_id: cfg.room || '', adults: 1, children: 0 }], quote: [], error: '', busy: false, key: uid(), t: null,
    init() { this.$watch('arrival', () => { if (this.departure <= this.arrival) this.departure = this.next(this.arrival); }); ['arrival', 'departure', 'plan', 'currency', 'promo'].forEach((k) => this.$watch(k, () => this.later())); this.$watch('lines', () => this.later()); this.load(); },
    next(d) { const x = new Date(d + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() + 1); return x.toISOString().slice(0, 10); },
    later() { clearTimeout(this.t); this.t = setTimeout(() => this.load(), 300); },
    async load() {
        if (!this.arrival || !this.departure) return;
        this.busy = true;
        const q = new URLSearchParams({ arrival: this.arrival, departure: this.departure, rate_plan_id: this.plan || '', currency: this.currency, promo_code: this.promo || '', adults: this.lines[0].adults || 1, children: this.lines[0].children || 0 });
        try { const r = await fetch(this.url + '?' + q, { headers: { Accept: 'application/json' } }); const j = await r.json(); if (!r.ok) throw new Error(j.message); this.quote = j; this.error = ''; } catch (e) { this.error = e.message; } finally { this.busy = false; }
    },
    of(id) { return this.quote.find((x) => x.id == id); },
}));

Alpine.data('cart', (cfg) => ({
    ...cfg, lines: [], cat: '', pick: null, mods: [], busy: false, key: uid(),
    get cats() { return [...new Set(this.shown.map((i) => i.category))]; },
    get shown() { return this.items.filter((i) => !this.outlet || i.outlet === undefined || i.outlet == this.outlet); },
    choose(i) { if (Object.keys(i.mods).length) { this.pick = i; this.mods = []; } else this.add(i, []); },
    add(i, mods) {
        const price = i.price + mods.reduce((s, m) => s + i.mods[m], 0), k = i.id + mods.join();
        const l = this.lines.find((x) => x.k === k);
        l ? l.quantity++ : this.lines.push({ k, menu_item_id: i.id, name: i.name, price, modifiers: [...mods], quantity: 1 });
        this.pick = null;
    },
    get total() { return this.lines.reduce((s, l) => s + l.price * l.quantity, 0); },
    fmt(v) { return this.after ? money(v) + ' ' + this.currency : this.currency + ' ' + money(v); },
    async place(extra = {}) {
        if (this.busy || !this.lines.length) return;
        this.busy = true;
        try {
            const r = await send(this.url, { outlet_id: this.outlet, idempotency_key: this.key, items: this.lines.map(({ menu_item_id, quantity, modifiers }) => ({ menu_item_id, quantity, modifiers })), ...extra });
            sessionStorage.setItem('flash', r.message + (r.total ? ' ' + r.total : '')); location.reload();
        } catch (e) { toast(e.message, true); this.busy = false; }
    },
}));

/** Pages marked data-live="15" refresh their #live block without interrupting someone who is typing. */
function live() {
    const el = document.querySelector('[data-live]');
    if (!el) return;
    setInterval(async () => {
        if (document.visibilityState !== 'visible' || document.querySelector('dialog[open]') || ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName) || el.querySelector('input:checked')) return;
        try {
            const r = await fetch(location.href);
            if (!r.ok || r.redirected) return;
            const n = new DOMParser().parseFromString(await r.text(), 'text/html').querySelector('[data-live]');
            if (n && n.innerHTML !== el.dataset.last) { el.dataset.last = n.innerHTML; el.innerHTML = n.innerHTML; paint(); }
        } catch { /* keep what is on screen */ }
    }, Number(el.dataset.live) * 1000);
}

window.Alpine = Alpine;
Alpine.start();
document.addEventListener('DOMContentLoaded', () => {
    paint(); charts(); live();
    const f = sessionStorage.getItem('flash');
    if (f) { sessionStorage.removeItem('flash'); toast(f); }
    // Stops a double click from submitting twice.
    document.addEventListener('submit', (e) => { const f = e.target; if (e.defaultPrevented || f.method === 'get') return; if (f.dataset.sent) { e.preventDefault(); return; } f.dataset.sent = 1; setTimeout(() => delete f.dataset.sent, 4000); });
});
if ('serviceWorker' in navigator && location.protocol === 'https:') navigator.serviceWorker.register('/sw.js');
