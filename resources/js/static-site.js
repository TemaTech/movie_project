import '../css/cinematic.css';
import '../css/movie-modal.css';
import '../css/ai-analysis.css';
import '../css/filter-modal.css';
import '../css/static-site.css';
import '../css/movie-page.css';
import { openMovieModal, setUsdJpy } from './static-modal';
import {
    JAPAN_ORIGIN_PAGES,
    activeFilterCount,
    bindFilterModal,
    filterMovies,
    japanOrigin,
    renderFilterModal,
    updateFilterBadges,
} from './static-filters';
import {
    bindNowPlaying,
    renderNowPlaying,
} from './now-playing';
import { fitRankingTitles, watchRankingTitleFit } from './fit-ranking-titles';

const PER_PAGE = 100; // ExportStaticSite::RANKING_PAGE_SIZE と揃える
const app = document.querySelector('#app');
let siteData = null;
let nowPlayingData = null;
let nowPlayingRequest = null;
// /now/ と /now/global/ の <title> は日付入りでビルド時に書き出す（ExportStaticSite::nowJapanSeoTitle・nowGlobalSeoTitle）。クライアントで上書きしない。
const initialPath = window.location.pathname.replace(/\/+$/, '');
const initialNowJapanTitle = initialPath === '/now' ? document.title : '';
const initialNowGlobalTitle = initialPath === '/now/global' ? document.title : '';
const newsCatalog = new Map();

const defaultState = () => ({
    view: 'ranking',
    region: 'global',
    origin: 'all',
    category: 'all',
    showingOnly: false,
    genres: [],
    years: [],
    matchMode: 'and',
    globalPage: 1,
    japanPage: 1,
    nowSort: 'delta',
});

const state = defaultState();

const escapeHtml = (value = '') => String(value).replace(/[&<>'"]/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;',
}[char]));

const posterUrl = (url) => {
    if (!url) return '';
    if (url.startsWith('http') || url.startsWith('/')) return url;
    return `/${url}`;
};

const posterStyle = (url) => {
    const normalized = posterUrl(url);
    return normalized ? `style="background-image:url('${escapeHtml(normalized)}')"` : '';
};

const titleClass = (title) => {
    const length = [...title].length;
    if (length > 35) return 'title-long';
    if (length > 20) return 'title-medium';
    return 'title-short';
};

const revenueBarWidth = (movie, isJapan) => {
    const revenueVal = movie.boxOffice / 100000000;
    const maxRevenue = isJapan ? 150 : 3;
    return Math.min((revenueVal / maxRevenue) * 100, 100);
};

const showOriginalTitle = (movie) => {
    const country = movie.productionCountry || '';
    return movie.originalTitle
        && movie.originalTitle !== movie.title
        && country !== 'JP'
        && country !== '日本';
};

const aiOverlay = (analysis) => {
    if (!analysis) return '';
    return `<button type="button" class="ai-trigger-btn" aria-label="AI分析を表示">
        <svg class="ai-sparkle-icon" viewBox="0 0 24 24" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
            <path d="M12 0L14.59 9.41L24 12L14.59 14.59L12 24L9.41 14.59L0 12L9.41 9.41L12 0Z"/>
        </svg>
    </button>
    <div class="ai-overlay">
        <span class="ai-overlay-label">AI Analysis</span>
        <div class="ai-overlay-content">${escapeHtml(analysis)}</div>
    </div>`;
};

function newsId(movie) {
    return String(movie.id || movie.key || '');
}

function rememberNews(movie) {
    const id = newsId(movie);
    if (!id || !movie.news?.length) return;
    newsCatalog.set(id, movie);
}

function newsButton(movie) {
    const id = newsId(movie);
    if (!id || !movie.news?.length) return '';
    rememberNews(movie);
    return `<button type="button" class="news-trigger-btn" data-open-news="${escapeHtml(id)}" aria-label="${escapeHtml(movie.title)}の興行収入ニュース">News</button>`;
}

function safeNewsUrl(url) {
    try {
        const parsed = new URL(url);
        if (parsed.protocol !== 'https:' || parsed.hostname !== 'news.yahoo.co.jp') return '';
        if (!parsed.pathname.startsWith('/articles/')) return '';
        return `${parsed.origin}${parsed.pathname}`;
    } catch {
        return '';
    }
}

function formatNewsDate(iso) {
    if (!iso) return '';
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    return `${date.getMonth() + 1}/${date.getDate()}`;
}

function ensureNewsModal() {
    if (document.getElementById('newsModal')) return;
    document.body.insertAdjacentHTML('beforeend', `<div id="newsModal" class="news-modal-overlay" hidden>
        <div class="news-modal" role="dialog" aria-modal="true" aria-labelledby="newsModalTitle">
            <button type="button" class="news-modal-close" aria-label="閉じる">&times;</button>
            <p class="news-modal-kicker">Box office news</p>
            <h2 id="newsModalTitle" class="news-modal-title"></h2>
            <div id="newsModalList" class="news-modal-list"></div>
            <p class="news-modal-note">見出しは Yahoo!ニュースに掲載された各媒体の記事へのリンクです。興行収入の数字は報道の引用で、このランキングの集計とは一致しないことがあります。</p>
        </div>
    </div>`);
    const overlay = document.getElementById('newsModal');
    overlay.addEventListener('click', (event) => {
        if (event.target === overlay) closeNewsModal();
    });
    overlay.querySelector('.news-modal-close').addEventListener('click', closeNewsModal);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !overlay.hidden) closeNewsModal();
    });
}

function openNewsModal(id) {
    const movie = newsCatalog.get(id);
    if (!movie) return;
    ensureNewsModal();
    const overlay = document.getElementById('newsModal');
    document.getElementById('newsModalTitle').textContent = movie.title;
    const links = (movie.news || []).map((article) => {
        const url = safeNewsUrl(article.url);
        if (!url) return '';
        const date = formatNewsDate(article.publishedAt);
        return `<a class="news-link" href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">
            <span class="news-link-source">${escapeHtml(article.source || 'Yahoo!ニュース')}</span>
            <span class="news-link-title">${escapeHtml(article.title || '')}</span>
            ${date ? `<time class="news-link-date">${escapeHtml(date)}</time>` : ''}
        </a>`;
    }).filter(Boolean).join('');
    document.getElementById('newsModalList').innerHTML = links || '<p class="news-modal-empty">表示できる記事がありません。</p>';
    overlay.hidden = false;
    overlay.querySelector('.news-modal-close').focus();
}

function closeNewsModal() {
    const overlay = document.getElementById('newsModal');
    if (overlay) overlay.hidden = true;
}

function bindNewsModal() {
    ensureNewsModal();
    document.querySelectorAll('[data-open-news]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            openNewsModal(button.dataset.openNews);
        });
    });
}

function parseStateFromUrl() {
    const params = new URLSearchParams(window.location.search);
    const next = defaultState();
    const path = window.location.pathname.replace(/\/+$/, '') || '/';
    if (path === '/now/global') {
        next.view = 'now';
        next.region = 'global';
    } else if (path === '/now') {
        next.view = 'now';
        next.region = params.get('now_region') === 'global' ? 'global' : 'japan';
    } else if (params.get('tab') === 'now') {
        // 旧URL互換: /?tab=now&now_region=global
        next.view = 'now';
        next.region = params.get('now_region') === 'global' ? 'global' : 'japan';
    } else if (path === '/japan' || params.get('tab') === 'japan') {
        next.view = 'ranking';
        next.region = 'japan';
    } else if (path.startsWith('/japan/') && Object.prototype.hasOwnProperty.call(JAPAN_ORIGIN_PAGES, path.slice('/japan/'.length))) {
        // /japan/hoga/・/japan/yoga/ は、邦画・洋画を選んだ日本ランキング
        next.view = 'ranking';
        next.region = 'japan';
        next.origin = path.slice('/japan/'.length);
    } else {
        next.view = 'ranking';
        next.region = 'global';
    }
    next.nowSort = ['pace', 'total', 'rank', 'days'].includes(params.get('now_sort')) ? params.get('now_sort') : 'delta';
    next.category = params.get('category') || 'all';
    next.showingOnly = params.get('showing') === '1';
    next.genres = params.get('genres') ? params.get('genres').split(',').filter(Boolean) : [];
    next.years = params.get('years') ? params.get('years').split(',').filter(Boolean) : [];
    next.matchMode = params.get('match_mode') === 'or' ? 'or' : 'and';
    next.globalPage = Math.max(1, Number.parseInt(params.get('global_page') || '1', 10) || 1);
    next.japanPage = Math.max(1, Number.parseInt(params.get('japan_page') || '1', 10) || 1);
    return next;
}

function buildUrl(nextState) {
    if (nextState.view === 'now') {
        const base = nextState.region === 'global' ? '/now/global/' : '/now/';
        const params = new URLSearchParams();
        if (nextState.nowSort !== 'delta') params.set('now_sort', nextState.nowSort);
        const query = params.toString();
        return query ? `${base}?${query}` : base;
    }
    const params = new URLSearchParams();
    if (nextState.category && nextState.category !== 'all') params.set('category', nextState.category);
    if (nextState.showingOnly) params.set('showing', '1');
    if (nextState.genres.length) params.set('genres', nextState.genres.join(','));
    if (nextState.years.length) params.set('years', nextState.years.join(','));
    if (nextState.matchMode && nextState.matchMode !== 'and') params.set('match_mode', nextState.matchMode);
    if (nextState.globalPage > 1) params.set('global_page', String(nextState.globalPage));
    if (nextState.japanPage > 1) params.set('japan_page', String(nextState.japanPage));
    const query = params.toString();
    const origin = japanOrigin(nextState);
    const base = origin ? JAPAN_ORIGIN_PAGES[origin].path : (nextState.region === 'japan' ? '/japan/' : '/');
    if (!query) return base;
    return base === '/' ? `/?${query}` : `${base}?${query}`;
}

function syncUrl(replace = false) {
    const url = buildUrl(state);
    const method = replace ? 'replaceState' : 'pushState';
    window.history[method]({}, '', url);
}

function currentPage() {
    return state.region === 'japan' ? state.japanPage : state.globalPage;
}

function setCurrentPage(page) {
    if (state.region === 'japan') {
        state.japanPage = page;
    } else {
        state.globalPage = page;
    }
}

function getRankedMovies(data) {
    const filtered = filterMovies(data[state.region], state);
    return filtered.map((movie, index) => ({ ...movie, rank: index + 1 }));
}

function getPageMovies(rankedMovies) {
    const page = currentPage();
    const start = (page - 1) * PER_PAGE;
    return rankedMovies.slice(start, start + PER_PAGE);
}

// ExportsSeriesPages::seriesAllTimeRankHtml と同じ印。シリーズ順位の下に、ページの地域（日本・世界）の歴代ランキング順位を小さく出す。
function allTimeRankLabel(movie, isJapan) {
    const position = Number(movie.rankingPosition);
    if (!Number.isInteger(position) || position <= 0) return '';
    const region = isJapan ? '日本' : '世界';
    return `<span class="list-rank-alltime" title="${region}の歴代ランキング順位" aria-label="${region}の歴代${position}位">(${position})</span>`;
}

// ExportStaticSite::forecastBadgeHtml と同じ印。予想（試算）がある公開中作品だけ。作品ページの予想欄へ飛ぶ。
function forecastChip(movie) {
    const href = movie.forecastBadge?.href;
    if (!href || !href.startsWith('/movies/')) return '';
    return `<a class="news-trigger-btn forecast-chip" href="${escapeHtml(href)}">${escapeHtml(movie.forecastBadge.label || '予想あり')}</a>`;
}

function isSeriesPage() {
    return document.body?.dataset?.page === 'series';
}

function seriesRankLabel(movie) {
    const rank = Number(movie.rank);
    return Number.isInteger(rank) && rank > 0 ? String(rank) : '—';
}

function seriesStatusBadge(movie) {
    if (movie.unreleased) {
        return '<div class="upcoming-badge-card">公開予定</div>';
    }
    if (movie.isActive) {
        return '<div class="active-badge-card">公開中</div>';
    }
    return '';
}

function medalClass(movie) {
    const rank = Number(movie.rank);
    return Number.isInteger(rank) && rank >= 1 && rank <= 3 ? ` rank-${rank}` : '';
}

function movieCard(movie) {
    const url = posterUrl(movie.posterUrl);
    const subtitle = showOriginalTitle(movie)
        ? `<div class="movie-title-en">${escapeHtml(movie.originalTitle)}</div>` : '';
    const bgImage = url ? `<div class="card-bg-image" style="background-image:url('${escapeHtml(url)}')"></div>` : '';
    const rankClass = Number.isInteger(Number(movie.rank)) && Number(movie.rank) > 0 ? `rank-${movie.rank}` : 'rank-none';
    return `<article class="top-card ${rankClass} ${movie.isActive ? 'active-movie' : ''}${movie.news?.length ? ' has-news' : ''}" data-movie-id="${escapeHtml(movie.id)}" role="button" tabindex="0" aria-label="${escapeHtml(movie.title)}の詳細を見る">
        ${isSeriesPage() ? seriesStatusBadge(movie) : (movie.isActive ? '<div class="active-badge-card">公開中</div>' : '')}
        <div class="rank-badge">${isSeriesPage() ? escapeHtml(seriesRankLabel(movie)) : movie.rank}</div>
        <div class="card-poster ${url ? '' : 'poster-placeholder'}" ${posterStyle(movie.posterUrl)}></div>
        ${bgImage}
        ${titleLine(movie)}
        ${subtitle}
        <div class="revenue-container">
            <div class="revenue-main" style="color: var(--accent-gold);">${escapeHtml(movie.revenue)}</div>
            ${movie.revenueYen ? `<div class="revenue-sub">${escapeHtml(movie.revenueYen)}</div>` : ''}
            ${movie.momentum?.deltaLabel ? `<div class="momentum-badge">${escapeHtml(movie.momentum.deltaLabel)}</div>` : ''}
        </div>
        ${aiOverlay(movie.analysis)}
    </article>`;
}

function movieRow(movie, isJapan) {
    const url = posterUrl(movie.posterUrl);
    const subtitle = showOriginalTitle(movie)
        ? `<span class="movie-title-en">${escapeHtml(movie.originalTitle)}</span>` : '';
    const bgImage = url ? `<div class="list-bg-image" style="background-image:url('${escapeHtml(url)}')"></div>` : '';
    const barWidth = isSeriesPage() && (movie.metric === 'distributor_rentals' || movie.unreleased) ? 0 : revenueBarWidth(movie, isJapan);
    const rental = movie.metric === 'distributor_rentals' ? ' is-rental' : '';
    const upcoming = movie.unreleased ? ' is-upcoming' : '';
    const rankLabel = isSeriesPage() ? seriesRankLabel(movie) : movie.rank;
    const rankClass = isSeriesPage() && seriesRankLabel(movie) === '—' ? ' list-rank-unranked' : '';
    const allTime = isSeriesPage() ? allTimeRankLabel(movie, isJapan) : '';
    return `<article class="list-item${medalClass(movie)} ${movie.isActive ? 'active-movie' : ''} ${isJapan ? 'is-japan' : ''}${movie.news?.length ? ' has-news' : ''}${rental}${upcoming}" data-movie-id="${escapeHtml(movie.id)}" role="button" tabindex="0" aria-label="${escapeHtml(movie.title)}の詳細を見る">
        ${isSeriesPage() ? seriesStatusBadge(movie) : (movie.isActive ? '<div class="active-badge-card">公開中</div>' : '')}
        <div class="revenue-bar-bg" style="width: ${barWidth}%;"></div>
        ${bgImage}
        <div class="list-rank${rankClass}${allTime ? ' has-alltime' : ''}"><span class="list-rank-num">${rankLabel}</span>${allTime}</div>
        <div class="list-info">
            ${titleLine(movie)}
            ${subtitle}
        </div>
        <div class="list-revenue">
            <span class="revenue-main">${escapeHtml(movie.revenue)}</span>
            ${movie.revenueYen ? `<span class="revenue-sub">${escapeHtml(movie.revenueYen)}</span>` : ''}
            ${movie.momentum?.deltaLabel ? `<span class="momentum-badge">${escapeHtml(movie.momentum.deltaLabel)}</span>` : ''}
        </div>
        ${aiOverlay(movie.analysis)}
    </article>`;
}

function renderPagination(totalItems) {
    const totalPages = Math.ceil(totalItems / PER_PAGE);
    if (totalPages <= 1) return '';

    const page = currentPage();
    const prevState = { ...state };
    prevState[state.region === 'japan' ? 'japanPage' : 'globalPage'] = Math.max(1, page - 1);
    const nextState = { ...state };
    nextState[state.region === 'japan' ? 'japanPage' : 'globalPage'] = Math.min(totalPages, page + 1);

    const prev = page > 1
        ? `<a href="${buildUrl(prevState)}" class="pagination-btn" data-page="${page - 1}" rel="prev">&lsaquo; 前へ</a>`
        : '<span class="pagination-btn disabled" aria-disabled="true">&lsaquo; 前へ</span>';
    const next = page < totalPages
        ? `<a href="${buildUrl(nextState)}" class="pagination-btn" data-page="${page + 1}" rel="next">次へ &rsaquo;</a>`
        : '<span class="pagination-btn disabled" aria-disabled="true">次へ &rsaquo;</span>';

    return `<nav role="navigation" aria-label="Pagination Navigation" class="cinematic-pagination">${prev}${next}</nav>`;
}

function findMovie(data, movieId) {
    const pools = [...(data.global || []), ...(data.japan || [])];
    const fromRankings = pools.find((movie) => movie.id === movieId);
    if (fromRankings) return fromRankings;
    const boards = [...(nowPlayingData?.japan?.board || []), ...(nowPlayingData?.global?.board || [])];
    const fromBoard = boards.find((movie) => movie.key === movieId || movie.id === movieId);
    return fromBoard ? { ...fromBoard, id: fromBoard.key || fromBoard.id } : null;
}

function bindAiOverlays() {
    document.querySelectorAll('.ai-trigger-btn').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.stopPropagation();
            event.preventDefault();
            const card = button.closest('.top-card, .list-item');
            const overlay = card?.querySelector('.ai-overlay');
            if (!overlay) return;
            const isVisible = overlay.classList.contains('visible');
            document.querySelectorAll('.ai-overlay.visible').forEach((item) => item.classList.remove('visible'));
            document.querySelectorAll('.ai-trigger-btn.active').forEach((item) => item.classList.remove('active'));
            if (!isVisible) {
                overlay.classList.add('visible');
                button.classList.add('active');
            }
        });
    });

    document.querySelectorAll('.ai-overlay').forEach((overlay) => {
        overlay.addEventListener('click', (event) => {
            event.stopPropagation();
            event.preventDefault();
            overlay.classList.remove('visible');
            overlay.closest('.top-card, .list-item')?.querySelector('.ai-trigger-btn')?.classList.remove('active');
        });
    });
}

function moviePageHref(movie) {
    return `/movies/${encodeURIComponent(movie.slug || movie.key || movie.id)}/`;
}

function clickedElement(event) {
    const node = event.target;
    if (node instanceof Element) return node;
    return node?.parentElement instanceof Element ? node.parentElement : null;
}

function movieTitleHtml(movie, style = '') {
    const styleAttr = style ? ` style="${style}"` : '';
    return `<a class="movie-title ${titleClass(movie.title)}" href="${escapeHtml(moviePageHref(movie))}"${styleAttr}>${escapeHtml(movie.title)}</a>`;
}

function movieFromPageLink(link) {
    if (!siteData) return null;
    let slug = '';
    try {
        slug = decodeURIComponent(link.pathname.replace(/\/+$/, '').split('/').pop() || '');
    } catch {
        return null;
    }
    const pools = [...(siteData.global || []), ...(siteData.japan || [])];
    return pools.find((movie) => movie.slug === slug || movie.id === slug || movie.key === slug) || null;
}

document.addEventListener('click', (event) => {
    const target = clickedElement(event);
    const link = target?.closest?.('#app a[href^="/movies/"]');
    if (!link || link.closest('.now-hero, .now-card, .now-waiting-row, .forecast-chip')) return;
    event.preventDefault();
    event.stopPropagation();
    const movie = movieFromPageLink(link);
    if (movie && state.view !== 'now') openMovieModal(movie);
}, true);

function titleLine(movie) {
    return `<div class="title-line">${movieTitleHtml(movie)}${newsButton(movie)}${forecastChip(movie)}</div>`;
}

function documentTitle() {
    if (state.view === 'now') {
        // ExportStaticSite::nowGlobalSeoTitle と揃える
        if (state.region === 'global') {
            return nowPlayingData?.globalSeoTitle
                || initialNowGlobalTitle
                || '最新 映画興行収入ランキング（世界・公開中）';
        }
        return nowPlayingData?.japanSeoTitle
            || initialNowJapanTitle
            || '最新 映画興行収入ランキング（日本・公開中）';
    }
    return rankingSeoTitle(state.region === 'japan', japanOrigin(state));
}

// ExportStaticSite::rankingSeoName と揃える
function rankingSeoName(isJapan, origin = null) {
    if (isJapan && origin) return JAPAN_ORIGIN_PAGES[origin].name;
    return isJapan ? '日本の歴代映画興行収入ランキング' : '世界の歴代映画興行収入ランキング';
}

// ExportStaticSite::rankingSeoTitle と揃える。年はデータ更新日（日本時間の "Y-m-d H:i:s"）の年。
// 件数はそのページ（日本全体・邦画・洋画）の作品数。ほかの絞り込みでは変えない。
function rankingSeoTitle(isJapan, origin = null) {
    const updated = isJapan ? siteData?.japanLastUpdated : siteData?.globalLastUpdated;
    const year = /^\d{4}/.test(updated || '') ? updated.slice(0, 4) : String(new Date().getFullYear());
    const japan = siteData?.japan || [];
    const count = isJapan ? (origin ? japan.filter((movie) => movie.origin === origin).length : japan.length) : 0;
    const top = count > 0 ? `TOP${count}` : '';
    return `${rankingSeoName(isJapan, origin)}${top}【${year}年最新】｜MUBIRAN`;
}

function bindMovieInteractions(data) {
    document.querySelectorAll('[data-open-modal]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            const movie = findMovie(data, button.dataset.openModal);
            if (movie) openMovieModal(movie);
        });
    });

    document.querySelectorAll('[data-movie-id]').forEach((element) => {
        const isNowCard = element.matches('.now-hero, .now-card, .now-waiting-row');
        const open = () => {
            const movie = findMovie(data, element.dataset.movieId);
            if (!movie) return;
            if (isNowCard) {
                window.location.assign(moviePageHref(movie));
                return;
            }
            openMovieModal(movie);
        };
        element.addEventListener('click', (event) => {
            const target = clickedElement(event);
            if (!target) return;
            if (target.closest('a, button, [data-open-modal]')) return;
            open();
        });
        element.addEventListener('keydown', (event) => {
            const target = clickedElement(event);
            if (target?.closest('a, button, [data-open-modal]')) return;
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                open();
            }
        });
    });
}

function renderFilterTrigger() {
    if (state.view === 'now') return '';
    return `<button type="button" class="filter-trigger-btn filter-mobile" aria-label="絞り込み">
        <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z"/>
        </svg>
        <span class="filter-text">絞り込み</span>
    </button>`;
}

function headerHtml() {
    const desktopFilter = state.view === 'now' ? '' : `<button type="button" class="filter-trigger-btn filter-desktop" aria-label="絞り込み">
        <svg class="filter-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z"/>
        </svg>
        <span class="filter-text">絞り込み</span>
    </button>`;
    const nowUrl = state.region === 'global' ? '/now/global/' : '/now/';
    const rankingUrl = japanOrigin(state) ? JAPAN_ORIGIN_PAGES[state.origin].path : (state.region === 'japan' ? '/japan/' : '/');
    // 邦画・洋画は日本ランキングだけの絞り込み。地域を切り替えたら外す。
    const regionUrl = (region) => buildUrl({ ...state, region, origin: 'all' });
    return `<header>
        <a href="/" class="logo-link" aria-label="MUBIRAN トップ"><img src="/images/logo.png" alt="MUBIRAN" class="logo-img"></a>
        <div class="header-controls">
            <div class="toggle-container view-toggle" role="group" aria-label="表示切替">
                <a href="${rankingUrl}" class="toggle-btn ${state.view === 'ranking' ? 'active' : ''}" data-view="ranking" id="btn-ranking">歴代</a>
                <a href="${nowUrl}" class="toggle-btn ${state.view === 'now' ? 'active' : ''}" data-view="now" id="btn-now">公開中</a>
            </div>
            <div class="toggle-container region-toggle" role="group" aria-label="地域切替">
                <a href="${regionUrl('global')}" class="toggle-btn ${state.region === 'global' ? 'active' : ''}" data-region="global" id="btn-global">世界</a>
                <a href="${regionUrl('japan')}" class="toggle-btn ${state.region === 'japan' ? 'active' : ''}" data-region="japan" id="btn-japan">日本</a>
            </div>
            ${renderFilterTrigger()}
        </div>
        ${desktopFilter}
    </header>`;
}

// 書き出し時に選んだ人気シリーズ・ブランド（ExportStaticSite::popularSeriesJsonScript）
const popularSeriesData = (() => {
    try {
        return JSON.parse(document.getElementById('popular-series')?.textContent || 'null') || {};
    } catch {
        return {};
    }
})();

// 日本語のパスを、書き出した HTML（UrlPath::encodeInternalHrefs）と同じパーセントエンコード表記にする。
function encodedPath(path) {
    try {
        return encodeURI(decodeURI(path));
    } catch {
        return path;
    }
}

// ExportStaticSite::popularSeriesHtml と同じマークアップ
function popularSeriesHtml(isJapan) {
    const links = (popularSeriesData[isJapan ? 'japan' : 'global'] || [])
        .filter((link) => link && typeof link.href === 'string' && link.href.startsWith('/series/') && link.name);
    if (!links.length) return '';
    const items = links.map((link) => `<a href="${escapeHtml(encodedPath(link.href))}">${escapeHtml(link.name)}</a>`).join(' · ');
    const allHref = isJapan ? '/series/' : '/series/global/';
    return `<nav class="popular-series" aria-label="人気のシリーズ・ブランド">
        <h2 class="popular-series-title">人気のシリーズ・ブランド</h2>
        <p class="popular-series-links">${items} （<a href="${allHref}">すべてのシリーズ</a>）</p>
    </nav>`;
}

function footerHtml() {
    const year = new Date().getFullYear();
    const usdJpy = Number.isFinite(Number(siteData?.usdJpy)) && Number(siteData.usdJpy) > 0
        ? String(Math.round(Number(siteData.usdJpy)))
        : '150';
    return `<footer><div class="container">
        <p class="site-footer-links"><a href="/series/">シリーズ興行収入</a> · <a href="/now/">公開中の動向</a> · <a href="/about/">このサイトについて</a> · <a href="/privacy/">プライバシーポリシー</a> · <a href="/feed.xml">RSS</a></p>
        <p>&copy; ${year} MUBIRAN. All rights reserved.</p>
        <p class="site-footer-attr">
            <a class="tmdb-attr" href="https://www.themoviedb.org/" target="_blank" rel="noreferrer">
                <img src="/images/tmdb-logo.svg" alt="The Movie Database (TMDB)" class="tmdb-logo" width="80" height="10">
            </a>
            日本の歴代興行収入は Wikipedia『<a href="https://ja.wikipedia.org/wiki/${encodeURIComponent('日本歴代興行成績上位の映画一覧')}" target="_blank" rel="noreferrer">日本歴代興行成績上位の映画一覧</a>』（<a href="https://creativecommons.org/licenses/by-sa/4.0/deed.ja" target="_blank" rel="noreferrer">CC BY-SA 4.0</a>）を出典としています。
        </p>
        <p class="site-footer-disclaimer">This website uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.</p>
        <p class="site-footer-disclaimer">世界興収の円換算は 1ドル=${usdJpy}円の概算です。</p>
    </div></footer>`;
}

function ensureNowPlaying() {
    if (nowPlayingData) return Promise.resolve(nowPlayingData);
    if (!nowPlayingRequest) {
        nowPlayingRequest = fetch('/data/now-playing.json')
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error('公開中データを読み込めませんでした。'))))
            .then((json) => {
                nowPlayingData = json;
                return json;
            });
    }
    return nowPlayingRequest;
}

function navigate(next) {
    Object.assign(state, next);
    syncUrl();
    if (state.view === 'now') {
        ensureNowPlaying()
            .then(() => render(siteData))
            .catch((error) => { app.innerHTML = `<p class="static-error">${escapeHtml(error.message)}</p>`; });
        return;
    }
    render(siteData);
}

function bindHeader() {
    document.querySelectorAll('[data-view]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            navigate({ view: button.dataset.view });
        });
    });
    document.querySelectorAll('[data-region]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            navigate({ region: button.dataset.region, origin: 'all' });
        });
    });
}

function renderNowBoard(data) {
    newsCatalog.clear();
    const regionKey = state.region === 'global' ? 'global' : 'japan';
    (nowPlayingData?.[regionKey]?.board || []).forEach(rememberNews);
    const title = state.region === 'japan' ? '公開中映画の勢い（日本）' : '公開中映画の勢い（世界）';
    app.innerHTML = `${headerHtml()}
    <main class="container">
        <h1 class="page-title now-page-title">${title}</h1>
        ${renderNowPlaying(nowPlayingData, state)}
    </main>
    ${footerHtml()}`;

    bindHeader();
    bindNowPlaying(app, (next) => {
        Object.assign(state, next);
        syncUrl();
        render(data);
    });
    bindMovieInteractions(data);
    bindNewsModal();
}

function render(data) {
    document.title = documentTitle();
    if (state.view === 'now') {
        if (!nowPlayingData) {
            ensureNowPlaying()
                .then(() => render(data))
                .catch((error) => { app.innerHTML = `<p class="static-error">${escapeHtml(error.message)}</p>`; });
            return;
        }
        renderNowBoard(data);
        return;
    }

    const allGenres = [...new Set([...data.global, ...data.japan].flatMap((movie) => movie.genres || []))]
        .filter((genre) => genre !== 'アニメーション' && genre !== 'アニメ')
        .sort((a, b) => a.localeCompare(b, 'ja'));

    const rankedMovies = getRankedMovies(data);
    const totalItems = rankedMovies.length;
    const totalPages = Math.max(1, Math.ceil(totalItems / PER_PAGE));

    if (currentPage() > totalPages) {
        setCurrentPage(totalPages);
        syncUrl(true);
    }

    newsCatalog.clear();
    const movies = getPageMovies(rankedMovies);
    const top = movies.filter((movie) => movie.rank <= 3);
    const rest = movies.filter((movie) => movie.rank > 3);
    const isJapan = state.region === 'japan';
    const title = rankingSeoName(isJapan, japanOrigin(state));
    const lastUpdated = isJapan ? data.japanLastUpdated : data.globalLastUpdated;

    app.innerHTML = `${headerHtml()}
    <main class="container">
        <h1 class="page-title" id="page-title">${title}</h1>
        ${movies.length
            ? `<section class="top-rankings">${top.map(movieCard).join('')}</section><section class="ranking-list">${rest.map((movie) => movieRow(movie, isJapan)).join('')}</section>`
            : '<p class="static-empty text-center text-white">データがありません。</p>'}
        ${lastUpdated ? `<div class="text-center mt-4 mb-5"><small class="static-updated">最終更新: ${escapeHtml(lastUpdated)}</small></div>` : ''}
        <div class="d-flex justify-content-center mt-4">${renderPagination(totalItems)}</div>
        ${popularSeriesHtml(isJapan)}
    </main>
    ${footerHtml()}
    ${renderFilterModal(allGenres, state)}`;

    bindHeader();

    document.querySelectorAll('.pagination-btn[data-page]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            setCurrentPage(Number.parseInt(link.dataset.page, 10));
            syncUrl();
            render(data);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
    });

    bindFilterModal(state, (nextFilters) => {
        Object.assign(state, nextFilters);
        setCurrentPage(1);
        syncUrl();
        render(data);
    });
    updateFilterBadges(activeFilterCount(state));
    bindMovieInteractions(data);
    bindAiOverlays();
    bindNewsModal();
    fitRankingTitles();
}

// 作品ページの「世界ランキング」「日本ランキング」は /#作品のid で来る（ExportStaticSite::moviePageHtml）。その行があるページを選ぶ。
function selectLinkedMovie(data) {
    let slug = '';
    try {
        slug = decodeURIComponent(window.location.hash.slice(1));
    } catch {
        return null;
    }
    if (!slug || state.view !== 'ranking') return null;
    const index = getRankedMovies(data).findIndex((movie) => (movie.slug || movie.id) === slug);
    if (index < 0) return null;
    setCurrentPage(Math.floor(index / PER_PAGE) + 1);
    return data[state.region].find((movie) => (movie.slug || movie.id) === slug) || null;
}

function revealLinkedMovie(movie) {
    const row = [...document.querySelectorAll('[data-movie-id]')].find((element) => element.dataset.movieId === movie.id);
    if (!row) return;
    row.scrollIntoView({ block: 'center', behavior: 'instant' });
    row.classList.add('is-linked');
    row.addEventListener('animationend', (event) => {
        if (event.animationName === 'linked-row') row.classList.remove('is-linked');
    });
}

function init(data) {
    siteData = data;
    if (data.usdJpy) setUsdJpy(data.usdJpy);
    Object.assign(state, parseStateFromUrl());
    const linked = selectLinkedMovie(data);
    syncUrl(true);
    render(data);
    if (linked) revealLinkedMovie(linked);

    window.addEventListener('popstate', () => {
        Object.assign(state, defaultState(), parseStateFromUrl());
        render(siteData);
    });
    watchRankingTitleFit(() => state.view === 'ranking');
}

function initSeries(series) {
    const region = series.region === 'japan' ? 'japan' : 'global';
    const movies = Array.isArray(series.movies) ? series.movies : [];
    siteData = {
        global: region === 'global' ? movies : [],
        japan: region === 'japan' ? movies : [],
        usdJpy: series.usdJpy,
    };
    state.region = region;
    state.view = 'ranking';
    if (series.usdJpy) setUsdJpy(series.usdJpy);

    const isJapan = region === 'japan';
    const listHost = document.querySelector('#series-ranking-list');
    if (listHost && movies.length) {
        listHost.innerHTML = movies.map((movie) => movieRow(movie, isJapan)).join('');
    }

    bindMovieInteractions(siteData);
    bindAiOverlays();
    fitRankingTitles();
}

function readEmbeddedSeries() {
    const embedded = document.getElementById('series-data');
    if (!embedded?.textContent?.trim()) return null;
    try {
        return JSON.parse(embedded.textContent);
    } catch {
        return null;
    }
}

function bootSeriesPage(root) {
    const embedded = readEmbeddedSeries();
    if (embedded) {
        initSeries(embedded);
        return;
    }
    fetch(root.dataset.seriesSrc)
        .then((response) => (response.ok ? response.json() : Promise.reject(new Error('シリーズデータを読み込めませんでした。'))))
        .then(initSeries)
        .catch((error) => {
            root.insertAdjacentHTML('afterbegin', `<p class="static-error">${escapeHtml(error.message)}</p>`);
        });
}

const seriesApp = document.querySelector('#app[data-series-src]');
if (seriesApp) {
    bootSeriesPage(seriesApp);
} else if (app) {
    fetch('/data/movies.json')
        .then((response) => response.ok ? response.json() : Promise.reject(new Error('ランキングデータを読み込めませんでした。')))
        .then(init)
        .catch((error) => { app.innerHTML = `<p class="static-error">${escapeHtml(error.message)}</p>`; });
}
