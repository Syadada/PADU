/**
 * PADU v2.5 Enterprise - Unified Core Application & Layout Script
 * Lokasi: public/js/app.js
 * Berisi seluruh state manager Alpine.js: paduLayoutApp, dtsenDataPageApp, dtsenApp,
 * serta preview handler, bulk search, column filters, dan security interceptors.
 */

// Helper CSRF Token dari Meta Tag
function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
}

// =========================================================================
// 1. GLOBAL LAYOUT APPLICATION STATE (paduLayoutApp)
// =========================================================================
function paduImportElapsedClock() {
    return {
        elapsedSeconds: 0,
        startedAt: 0,
        elapsedTimer: null,
        startElapsed() {
            this.stopElapsed();
            this.elapsedSeconds = 0;
            this.startedAt = performance.now();
            this.elapsedTimer = setInterval(() => {
                this.elapsedSeconds = Math.floor((performance.now() - this.startedAt) / 1000);
            }, 250);
        },
        stopElapsed() {
            if (this.elapsedTimer !== null) clearInterval(this.elapsedTimer);
            this.elapsedTimer = null;
        },
        formatElapsed() {
            const seconds = this.elapsedSeconds;
            return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
                .map(value => String(value).padStart(2, '0')).join(':');
        },
        destroy() {
            this.stopElapsed();
        }
    };
}

function paduLayoutApp() {
    try {
        localStorage.removeItem('padu_show_translated_labels');
        localStorage.removeItem('padu_show_translated_labels_v2');
    } catch (e) { }

    let initialShowTranslated = true;
    try {
        const stored = localStorage.getItem('padu_show_translated_labels_v3');
        if (stored !== null) {
            initialShowTranslated = (stored === 'true');
        }
    } catch (e) { }

    return {
        sidebarOpen: window.innerWidth >= 768
            ? (localStorage.getItem('padu_sidebar_open') !== 'false')
            : false,
        isMobile: window.innerWidth < 768,
        isMasked: localStorage.getItem('padu_is_masked') !== 'false',
        showTranslatedLabels: initialShowTranslated,

        toggleTranslatorMode() {
            this.showTranslatedLabels = !this.showTranslatedLabels;
            try {
                localStorage.setItem('padu_show_translated_labels_v3', this.showTranslatedLabels ? 'true' : 'false');
            } catch (e) { }
            window.dispatchEvent(new CustomEvent('padu-translator-changed', { detail: this.showTranslatedLabels }));
        },

        showExportModal: false,
        showClearModal: false,
        showPreviewModal: false,
        showLogModal: false,
        showImportProgressModal: false,
        previewData: null,

        // Console Logs State
        logList: [],
        logFilter: 'ALL',
        logPollingInterval: null,

        // Import Progress State
        importProgressPercent: 0,
        importProgressMessage: 'Menyiapkan pemrosesan data...',
        importEtaSeconds: 0,
        progressPollTimer: null,
        isProcessing: false,
        currentImportJob: null,

        get filteredLogs() {
            if (this.logFilter === 'ALL') return this.logList;
            return this.logList.filter(l => l.level === this.logFilter);
        },

        init() {
            window.paduApp = this;
            window.openPreview = (id) => this.openPreview(id);
            window.closeLogConsole = () => this.closeLogConsole();

            window.addEventListener('open-preview', (e) => {
                const targetId = (e && e.detail && (e.detail.id || e.detail)) ? (e.detail.id || e.detail) : e;
                this.openPreview(targetId);
            });

            window.addEventListener('resize', () => {
                const wasMobile = this.isMobile;
                this.isMobile = window.innerWidth < 768;
                if (wasMobile !== this.isMobile && !this.isMobile) {
                    this.sidebarOpen = localStorage.getItem('padu_sidebar_open') !== 'false';
                }
            });

            window.addEventListener('padu-masking-changed', (e) => {
                this.isMasked = !!e.detail;
            });
            window.addEventListener('padu-translator-changed', (e) => {
                this.showTranslatedLabels = !!e.detail;
            });
            window.addEventListener('open-clear-modal', () => {
                this.showClearModal = true;
            });

            this.fetchLogs();
        },

        toggleSidebar() {
            this.sidebarOpen = !this.sidebarOpen;
            if (!this.isMobile) {
                localStorage.setItem('padu_sidebar_open', this.sidebarOpen ? 'true' : 'false');
            }
        },

        closeSidebar() {
            this.sidebarOpen = false;
            if (!this.isMobile) {
                localStorage.setItem('padu_sidebar_open', 'false');
            }
        },

        openSidebar() {
            this.sidebarOpen = true;
            if (!this.isMobile) {
                localStorage.setItem('padu_sidebar_open', 'true');
            }
        },

        setMasked(val) {
            this.isMasked = val;
            localStorage.setItem('padu_is_masked', val ? 'true' : 'false');
            window.dispatchEvent(new CustomEvent('padu-masking-changed', { detail: val }));
        },

        toggleMasking() {
            this.setMasked(!this.isMasked);
        },

        formatEta(sec) {
            if (!sec || sec <= 0) return '5 detik';
            if (sec >= 60) {
                const m = Math.floor(sec / 60);
                const s = sec % 60;
                return m + ' m ' + (s < 10 ? '0' : '') + s + ' s';
            }
            return sec + ' detik';
        },

        openLogConsole() {
            window.location.href = "/dtsen/activity-logs";
        },

        closeLogConsole() {
            this.showLogModal = false;
        },

        async fetchLogs() {
            try {
                const res = await fetch('/dtsen/logs', {
                    headers: { 'Accept': 'application/json' }
                });
                if (res.ok) {
                    const data = await res.json();
                    if (data && data.success && Array.isArray(data.logs)) {
                        this.logList = data.logs;
                    }
                }
            } catch (e) { }
        },

        async clearSystemLogs() {
            if (!confirm('Bersihkan seluruh catatan log aktivitas sistem?')) return;
            try {
                const res = await fetch('/dtsen/logs/clear', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': 'application/json'
                    }
                });
                if (res.ok) {
                    this.fetchLogs();
                }
            } catch (e) { }
        },

        downloadSystemLogsTxt() {
            if (!this.filteredLogs || this.filteredLogs.length === 0) {
                alert('Belum ada log aktivitas untuk diekstrak.');
                return;
            }
            const text = this.filteredLogs.map(l => `[${l.timestamp}] [${l.level}] ${l.message}`).join('\r\n');
            const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            const d = new Date();
            link.href = url;
            link.download = `padu_activity_log_${d.toISOString().slice(0, 10)}.txt`;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            URL.revokeObjectURL(url);
        },

        copySystemLogs() {
            if (!this.filteredLogs || this.filteredLogs.length === 0) {
                alert('Belum ada log aktivitas untuk disalin.');
                return;
            }
            const text = this.filteredLogs.map(l => `[${l.timestamp}] [${l.level}] ${l.message}`).join('\n');
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    alert('Berhasil menyalin log aktivitas ke clipboard!');
                }).catch(() => {
                    this.fallbackCopyText(text);
                });
            } else {
                this.fallbackCopyText(text);
            }
        },

        fallbackCopyText(text) {
            const textArea = document.createElement('textarea');
            textArea.value = text;
            textArea.style.position = 'fixed';
            textArea.style.left = '-999999px';
            document.body.appendChild(textArea);
            textArea.focus();
            textArea.select();
            try {
                document.execCommand('copy');
                alert('Berhasil menyalin log aktivitas ke clipboard!');
            } catch (err) {
                alert('Gagal menyalin log aktivitas.');
            }
            document.body.removeChild(textArea);
        },

        async cancelCurrentImport() {
            if (!this.currentImportJob || !confirm('Batalkan proses injeksi dataset?')) return;
            try {
                const res = await fetch('/dtsen/cancel-import', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ job_id: this.currentImportJob })
                });
                const data = await res.json();
                if (!res.ok || !data.success) throw new Error(data.message || 'Pembatalan gagal.');
                this.importProgressMessage = 'Membatalkan impor...';
            } catch (err) {
                alert('Gagal membatalkan impor: ' + err.message);
            }
        },

        async openPreview(id) {
            if (!id && id !== 0) return;
            try {
                const res = await fetch('/dtsen/preview/' + id, {
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                });
                if (!res.ok) {
                    throw new Error(`HTTP ${res.status}`);
                }
                const data = await res.json();
                if (data && data.success && data.data) {
                    this.previewData = data.data;
                    this.showPreviewModal = true;
                } else {
                    alert(data.message || 'Data tidak ditemukan.');
                }
            } catch (err) {
                console.error('Gagal memuat rincian baris:', err);
                alert('Gagal memuat rincian data: ' + err.message);
            }
        },

        async startLocalImportSubmit(e) {
            if (e) e.preventDefault();
            if (this.isProcessing) return;
            this.isProcessing = true;
            this.showImportProgressModal = true;
            this.importProgressPercent = 0;
            this.importEtaSeconds = 0;
            this.importProgressMessage = 'Menyiapkan impor...';
            this.currentImportJob = null;
            try {
                const form = e.target;
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                });
                let result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Impor gagal.');
                if (result.job_id) {
                    this.currentImportJob = result.job_id;
                    do {
                        await new Promise(resolve => setTimeout(resolve, 1000));
                        const poll = await fetch('/dtsen/import-progress?job_id=' + encodeURIComponent(this.currentImportJob),
                            { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                        result = await poll.json();
                        if (!poll.ok) throw new Error(result.message || 'Status impor tidak tersedia.');
                        this.importProgressPercent = Math.min(99, result.percent || 0);
                        this.importEtaSeconds = result.eta_seconds || 0;
                        this.importProgressMessage = result.message || 'Menjalankan impor...';
                    } while (result.status === 'queued' || result.status === 'running');
                    if (result.status === 'cancelled') {
                        alert('Impor dibatalkan.');
                        return;
                    }
                    if (result.status !== 'completed') throw new Error(result.message || 'Impor gagal.');
                }
                this.importProgressPercent = 100;
                this.importProgressMessage = 'Proses berhasil!';
                window.location.href = '/dtsen/data';
            } catch (err) {
                alert('Gagal memproses data: ' + err.message);
            } finally {
                this.currentImportJob = null;
                this.showImportProgressModal = false;
                this.isProcessing = false;
            }
        }
    };
}

// =========================================================================
// 2. MASTER DATA PAGE APPLICATION STATE (dtsenDataPageApp)
// =========================================================================
function dtsenDataPageApp(allColKeys = [], focusColKeys = []) {
    if (!allColKeys || allColKeys.length === 0) {
        allColKeys = window.PADU_ALL_COL_KEYS || [];
    }
    if (!focusColKeys || focusColKeys.length === 0) {
        focusColKeys = window.PADU_FOCUS_COLS || [];
    }

    let savedCols = null;
    try {
        savedCols = JSON.parse(localStorage.getItem('padu_visible_columns'));
    } catch (e) { }

    const hasSaved = (savedCols !== null && Array.isArray(savedCols));
    const validSavedCols = hasSaved
        ? savedCols.filter(c => allColKeys.includes(c))
        : [];

    const hasFocus = Array.isArray(focusColKeys) && focusColKeys.length > 0;
    const initialCols = hasFocus
        ? focusColKeys.filter(c => allColKeys.includes(c))
        : (hasSaved ? validSavedCols : [...allColKeys]);

    return {
        showColumnModal: false,
        showRawExtraCols: false,
        isFocusMode: hasFocus,
        focusCols: hasFocus ? [...focusColKeys] : [],
        allAvailableCols: [...allColKeys],
        visibleCols: initialCols,
        trainingLoading: false,

        async trainNewColumns() {
            if (this.trainingLoading) return;
            if (!confirm('Jalankan deteksi & pelatihan otomatis untuk kolom baru ini? Sistem akan menganalisis tipe data, sebaran nilai, dan mendaftarkannya ke kamus metadata resmi.')) {
                return;
            }
            this.trainingLoading = true;
            try {
                const res = await fetch('/dtsen/train-active-columns', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': 'application/json'
                    }
                });
                const data = await res.json();
                if (data.success) {
                    alert('✅ ' + (data.message || 'Variabel baru berhasil dipelajari & didaftarkan ke kamus metadata!'));
                    window.location.reload();
                } else {
                    alert('⚠️ ' + (data.message || 'Gagal melatih variabel baru.'));
                }
            } catch (e) {
                alert('Terjadi kesalahan koneksi saat melatih variabel: ' + e.message);
            } finally {
                this.trainingLoading = false;
            }
        },

        // Atur Kolom Modal - Dropdown, Accordion & Filter State
        colModalSearch: '',
        selectedBlockFilter: 'all',
        allBlocksExpanded: false,
        expandedBlocks: {},

        isBlockExpanded(blockKey, defaultState = false) {
            if (this.colModalSearch && this.colModalSearch.trim().length > 0) return true;
            if (this.selectedBlockFilter !== 'all') {
                return this.selectedBlockFilter === blockKey;
            }
            if (this.expandedBlocks[blockKey] !== undefined) {
                return !!this.expandedBlocks[blockKey];
            }
            return this.allBlocksExpanded || defaultState;
        },

        toggleBlock(blockKey, defaultState = false) {
            const current = this.isBlockExpanded(blockKey, defaultState);
            this.expandedBlocks[blockKey] = !current;
        },

        expandAllBlocks() {
            this.allBlocksExpanded = true;
            this.expandedBlocks = {};
        },

        collapseAllBlocks() {
            this.allBlocksExpanded = false;
            this.expandedBlocks = {};
            this.selectedBlockFilter = 'all';
        },

        visibleCountInBlock(colKeys = []) {
            if (!Array.isArray(colKeys) || colKeys.length === 0) return 0;
            return colKeys.filter(k => this.isColVisible(k)).length;
        },

        selectAllInBlock(colKeys = []) {
            if (!Array.isArray(colKeys) || colKeys.length === 0) return;
            const set = new Set(this.visibleCols);
            colKeys.forEach(k => set.add(k));
            this.visibleCols = Array.from(set);
            try { localStorage.setItem('padu_visible_columns', JSON.stringify(this.visibleCols)); } catch (e) { }
        },

        deselectAllInBlock(colKeys = []) {
            if (!Array.isArray(colKeys) || colKeys.length === 0) return;
            const toRemove = new Set(colKeys);
            this.visibleCols = this.visibleCols.filter(k => !toRemove.has(k));
            try { localStorage.setItem('padu_visible_columns', JSON.stringify(this.visibleCols)); } catch (e) { }
        },

        openClearModal() {
            this.showClearModal = true;
            window.dispatchEvent(new CustomEvent('open-clear-modal'));
        },

        init() {
        },

        // State Bulk Search by NIK / KK Modal
        showBulkSearchModal: false,
        bulkSearchField: 'nik',
        bulkSearchInput: '',
        get bulkSearchCount() {
            if (!this.bulkSearchInput) return 0;
            const items = this.bulkSearchInput.split(/[\r\n,;\s]+/).map(s => s.trim().replace(/[^0-9A-Za-z]/g, '')).filter(Boolean);
            return (new Set(items)).size;
        },
        clearBulkSearch() {
            const url = new URL(window.location.href);
            url.searchParams.delete('bulk_search');
            url.searchParams.delete('bulk_field');
            url.searchParams.set('page', '1');
            url.hash = 'tabel-data';
            window.location.href = url.toString();
        },

        // State Filter Kolom Pivot Modal (Terpusat, Anti-Offscreen, & Pinned Footer)
        showFilterModal: false,
        activeFilterCol: null,
        activeFilterTitle: '',
        activeFilterType: 'general',
        filterSearchVal: '',
        filterMinVal: '',
        filterMaxVal: '',
        filterSelectedVals: [],
        filterDistinctValues: [],

        openPreview(id) {
            if (typeof window.openPreview === 'function') {
                window.openPreview(id);
            } else if (window.paduApp && typeof window.paduApp.openPreview === 'function') {
                window.paduApp.openPreview(id);
            } else {
                window.dispatchEvent(new CustomEvent('open-preview', { detail: { id } }));
            }
        },

        isColVisible(colKey) {
            if (!Array.isArray(this.visibleCols)) {
                return true;
            }
            return this.visibleCols.includes(colKey);
        },

        toggleCol(colKey) {
            if (this.visibleCols.includes(colKey)) {
                this.visibleCols = this.visibleCols.filter(c => c !== colKey);
            } else {
                this.visibleCols.push(colKey);
            }
            localStorage.setItem('padu_visible_columns', JSON.stringify(this.visibleCols));
        },

        resetCols() {
            this.visibleCols = [...allColKeys];
            this.isFocusMode = false;
            localStorage.setItem('padu_visible_columns', JSON.stringify(this.visibleCols));
        },

        deselectAllCols() {
            this.visibleCols = [];
            this.isFocusMode = false;
            localStorage.setItem('padu_visible_columns', JSON.stringify([]));
        },

        deselectAllExtraCols(extraKeys = []) {
            if (!extraKeys || extraKeys.length === 0) {
                this.visibleCols = this.visibleCols.filter(k => !k.match(/^r[0-9]/i) && !k.startsWith('col_'));
            } else {
                this.visibleCols = this.visibleCols.filter(k => !extraKeys.includes(k));
            }
            localStorage.setItem('padu_visible_columns', JSON.stringify(this.visibleCols));
        },

        // --- Controller Filter Kolom Modal (Terpusat & Anti-Offscreen) ---
        openColumnFilter(colKey, colTitle, filterType = 'general', distinctVals = [], currentVals = []) {
            this.activeFilterCol = colKey;
            this.activeFilterTitle = colTitle;
            this.activeFilterType = filterType;
            this.filterDistinctValues = Array.isArray(distinctVals) ? distinctVals : [];
            this.filterSelectedVals = Array.isArray(currentVals) ? [...currentVals] : [];
            this.filterSearchVal = (this.filterSelectedVals.length === 1) ? this.filterSelectedVals[0] : '';
            this.filterMinVal = '';
            this.filterMaxVal = '';
            this.showFilterModal = true;
            // Load the complete set of up to 100 distinct options for this column
            // on demand. Initial values are a bounded sample for fast page loads.
            fetch('/dtsen/column-options?column=' + encodeURIComponent(colKey), {
                headers: { 'Accept': 'application/json' }
            }).then(response => response.ok ? response.json() : null)
                .then(data => {
                    if (this.activeFilterCol === colKey && Array.isArray(data?.values) && data.values.length) {
                        this.filterDistinctValues = data.values;
                    }
                }).catch(() => {});
        },

        closeColumnFilter() {
            this.showFilterModal = false;
            this.activeFilterCol = null;
        },

        hasFilterVal(val) {
            if (val === null || val === undefined) return false;
            const target = String(val).trim().toLowerCase();
            return this.filterSelectedVals.some(v => String(v).trim().toLowerCase() === target);
        },

        toggleFilterVal(val) {
            if (this.hasFilterVal(val)) {
                const target = String(val).trim().toLowerCase();
                this.filterSelectedVals = this.filterSelectedVals.filter(v => String(v).trim().toLowerCase() !== target);
            } else {
                this.filterSelectedVals.push(String(val).trim());
            }
        },

        selectAllFilterVals() {
            if (this.filterSelectedVals.length >= this.filterDistinctValues.length) {
                this.filterSelectedVals = [];
            } else {
                this.filterSelectedVals = this.filterDistinctValues.map(v => String(v).trim());
            }
        },

        setSingleFilterVal(val) {
            this.filterSelectedVals = [String(val).trim()];
            this.applyActiveFilter();
        },

        applyFilterRange() {
            let min = parseInt(this.filterMinVal);
            let max = parseInt(this.filterMaxVal);
            let rangeStr = '';
            if (!isNaN(min) && !isNaN(max)) {
                rangeStr = min + ' - ' + max;
            } else if (!isNaN(min)) {
                rangeStr = '> ' + (min - 1);
            } else if (!isNaN(max)) {
                rangeStr = '< ' + (max + 1);
            }
            if (rangeStr) {
                this.filterSelectedVals = [rangeStr];
                this.applyActiveFilter();
            }
        },

        applyActiveFilter() {
            if (!this.activeFilterCol) return;
            const textQuery = this.filterSearchVal.trim();
            if (textQuery !== '') {
                if (this.filterSelectedVals.length === 0) {
                    this.filterSelectedVals = [textQuery];
                } else if (!this.filterSelectedVals.some(v => String(v).toLowerCase() === textQuery.toLowerCase())) {
                    this.filterSelectedVals.push(textQuery);
                }
            }
            const url = new URL(window.location.href);
            if (this.filterSelectedVals.length > 0) {
                url.searchParams.set(this.activeFilterCol, this.filterSelectedVals.join(','));
            } else {
                url.searchParams.delete(this.activeFilterCol);
            }
            url.searchParams.set('page', '1');
            url.hash = 'tabel-data';
            this.showFilterModal = false;
            window.location.href = url.toString();
        },

        clearActiveFilter() {
            if (!this.activeFilterCol) return;
            const url = new URL(window.location.href);
            url.searchParams.delete(this.activeFilterCol);

            const synonyms = {
                'jenis_kelamin': ['gender', 'jk', 'sex'],
                'usia': ['umur', 'age'],
                'gaji_bulanan': ['gaji', 'pendapatan', 'income', 'salary', 'penghasilan'],
                'desil_nasional': ['desil', 'desil_kesejahteraan'],
                'status_bekerja': ['pekerjaan', 'status_kerja'],
                'nomor_induk_kependudukan': ['nik', 'no_nik'],
                'nomor_kartu_keluarga': ['kk', 'no_kk'],
                'pendidikan': ['pendidikan_terakhir', 'ijazah_tertinggi_yang_dimiliki'],
                'status_kawin': ['status_pernikahan']
            };
            if (synonyms[this.activeFilterCol]) {
                synonyms[this.activeFilterCol].forEach(s => url.searchParams.delete(s));
            }

            url.searchParams.set('page', '1');
            url.hash = 'tabel-data';
            this.showFilterModal = false;
            window.location.href = url.toString();
        }
    };
}

// =========================================================================
// 3. OVERVIEW / HOME APPLICATION STATE (dtsenApp alias)
// =========================================================================
function dtsenApp(allColKeys = []) {
    return dtsenDataPageApp(allColKeys);
}

// =========================================================================
// 4. SCROLL TO TABLE TOP PRESERVATION
// =========================================================================
function scrollToTableTop() {
    const el = document.getElementById('tabel-data');
    if (el) {
        const rect = el.getBoundingClientRect();
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        const targetPos = scrollTop + rect.top - 75;
        window.scrollTo({ top: targetPos, behavior: 'instant' });
    }
}

document.addEventListener('click', function (e) {
    const link = e.target.closest('a[href*="#tabel-data"]');
    if (link && document.getElementById('tabel-data')) {
        const el = document.getElementById('tabel-data');
        const rect = el.getBoundingClientRect();
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        sessionStorage.setItem('padu_table_top_pos', (scrollTop + rect.top - 75).toString());
    }
});

document.addEventListener('submit', function (e) {
    const form = e.target.closest('form[action*="#tabel-data"]');
    if (form && document.getElementById('tabel-data')) {
        const el = document.getElementById('tabel-data');
        const rect = el.getBoundingClientRect();
        const scrollTop = window.pageYOffset || document.documentElement.scrollTop;
        sessionStorage.setItem('padu_table_top_pos', (scrollTop + rect.top - 75).toString());
    }
});

document.addEventListener('DOMContentLoaded', function () {
    if (window.location.hash.includes('tabel-data')) {
        const savedPos = sessionStorage.getItem('padu_table_top_pos');
        if (savedPos !== null) {
            window.scrollTo({ top: parseInt(savedPos, 10), behavior: 'instant' });
        } else {
            scrollToTableTop();
        }
    }
});

// =========================================================================
// 5. GLOBAL SESSION TIMEOUT & REQUEST INTERCEPTORS
// =========================================================================
(function () {
    const loginUrl = "/login?timeout=1";

    // 1. Intersep Fetch API Global (Tangani HTTP 401 Unauthorized / HTTP 419 Page Expired)
    if (window.fetch) {
        const rawFetch = window.fetch;
        window.fetch = async function (...args) {
            try {
                const response = await rawFetch.apply(this, args);
                if (response.status === 401 || response.status === 419) {
                    window.location.href = loginUrl;
                    return response;
                }
                return response;
            } catch (err) {
                throw err;
            }
        };
    }

    // 2. Intersep XMLHttpRequest Global
    if (window.XMLHttpRequest) {
        const rawOpen = XMLHttpRequest.prototype.open;
        XMLHttpRequest.prototype.open = function () {
            this.addEventListener('load', function () {
                if (this.status === 401 || this.status === 419) {
                    window.location.href = loginUrl;
                }
            });
            return rawOpen.apply(this, arguments);
        };
    }

    // 3. Monitor Inaktivitas Otomatis 15 Menit
    let inactivityTimer;
    const TIMEOUT_MS = 15 * 60 * 1000;

    function resetInactivityTimer() {
        clearTimeout(inactivityTimer);
        inactivityTimer = setTimeout(() => {
            window.location.href = loginUrl;
        }, TIMEOUT_MS);
    }

    ['mousedown', 'mousemove', 'keydown', 'scroll', 'touchstart', 'click'].forEach(evt => {
        window.addEventListener(evt, resetInactivityTimer, { passive: true });
    });

    resetInactivityTimer();
})();
