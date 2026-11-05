import { useCallback, useEffect, useState } from "react";
import HelpSearch from "../components/help/HelpSearch";
import HelpSearchResults from "../components/help/HelpSearchResults";
import PopularArticles from "../components/help/PopularArticles";
import HelpCategories from "../components/help/HelpCategories";
import HelpCategoryView from "../components/help/HelpCategoryView";
import HelpPanel from "../components/help/HelpPanel";
import HelpArticleViewer from "../components/help/HelpArticleViewer";
import BugReportForm from "../components/help/BugReportForm";
import useLoad from "../hooks/help/useLoad";
import useDebouncedValue from "../hooks/help/useDebouncedValue";
import { fetchArticle, fetchCategories, fetchPopular, searchArticles } from "../utils/help/helpApi";
import { readArticleParam, writeArticleParam } from "../utils/help/articleParam";
import { clearBugReportParams, readBugReportIntent } from "../utils/help/bugReportIntent";

const MIN_QUERY = 2;
const NO_RESULTS = { items: [] };

export default function HelpCentre() {
    const [query, setQuery] = useState("");
    const [categorySlug, setCategorySlug] = useState(null);

    // ?article=slug is read once: it is the requested initial state, not a source of truth.
    const [activeArticle, setActiveArticle] = useState(() => {
        const slug = readArticleParam();
        return slug ? { slug, title: null } : null;
    });

    const [bugIntent] = useState(readBugReportIntent);
    const [bugReportOpen, setBugReportOpen] = useState(bugIntent.open);
    const [bugReportPage, setBugReportPage] = useState(bugIntent.page);
    const categories = useLoad((signal) => fetchCategories({ signal }), []);
    const popular = useLoad((signal) => fetchPopular({ signal }), []);
    const trimmed = query.trim();
    const debounced = useDebouncedValue(trimmed, 250);
    const searching = trimmed.length >= MIN_QUERY;

    const search = useLoad(
        (signal) => (debounced.length >= MIN_QUERY ? searchArticles(debounced, { signal }) : Promise.resolve(NO_RESULTS)),
        [debounced]
    );
    
    const searchPending = trimmed !== debounced || search.status === "loading";
    const articleSlug = activeArticle?.slug ?? null;

    const article = useLoad(
        (signal) => (articleSlug ? fetchArticle(articleSlug, { signal }) : Promise.resolve(null)),
        [articleSlug]
    );

    const panelOpen = Boolean(activeArticle) || bugReportOpen;
    const openArticle = (slug, title) => setActiveArticle({ slug, title: title ?? null });

    const closePanel = () => {
        setActiveArticle(null);
        setBugReportOpen(false);
    };

    // Manual opens carry no originating-page context.
    const openBugReport = useCallback(() => {
        setBugReportPage("");
        setBugReportOpen(true);
    }, []);

    useEffect(() => {
        writeArticleParam(articleSlug);
    }, [articleSlug]);

    // Consume ?report=bug&from=... after handling it (safe if run twice in StrictMode).
    useEffect(() => {
        if (bugIntent.open) clearBugReportParams();
    }, [bugIntent.open]);

    // The global PHP footer's "Report a Bug" is a normal link (works without JS).
    // On this page, open the panel in place instead of reloading.
    useEffect(() => {
        const handleClick = (event) => {
            if (event.defaultPrevented || event.button !== 0) return;
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest?.("[data-bug-report-link]");
            if (!link) return;
            event.preventDefault();
            openBugReport();
        };

        document.addEventListener("click", handleClick);
        return () => document.removeEventListener("click", handleClick);
    }, [openBugReport]);

    const loadedTitle = article.status === "ready" ? article.data?.article?.title : null;
    const articleTitle = loadedTitle
        ?? activeArticle?.title
        ?? (article.status === "missing" ? "Article unavailable" : "Help article");

    return (
        <div className="akd-help">
            <section className="akd-help__hero">
                <h1 className="akd-help__title">Help Centre</h1>
                <p className="akd-help__subtitle">
                    Find answers, learn how things work, or get help with a problem.
                </p>

                <HelpSearch value={query} onChange={setQuery} />

                {searching && (
                    <HelpSearchResults query={trimmed} results={search.data?.items ?? []}
                        loading={searchPending} failed={!searchPending && search.status === "error"}
                        onSelectArticle={openArticle}
                    />
                )}
            </section>

            {!searching && (
                <div className="akd-help__body">
                    {categorySlug ? (
                        <HelpCategoryView slug={categorySlug} onBack={() => setCategorySlug(null)}
                            onSelectArticle={openArticle}
                        />
                    ) : (
                        <>
                            {popular.status === "ready" && (
                                <PopularArticles articles={popular.data.items}
                                    onSelectArticle={openArticle}
                                />
                            )}

                            <HelpCategories state={categories} onSelectCategory={setCategorySlug} />
                        </>
                    )}

                    <section className="akd-help__support">
                        <h2 className="akd-help__support-title">Still need help?</h2>

                        <p className="akd-help__support-text">
                            Can't find what you're looking for? Use Contact or
                            Report a Bug in the footer below.
                        </p>
                    </section>
                </div>
            )}

            <HelpPanel open={panelOpen} onClose={closePanel}
                title={bugReportOpen ? "Report a Bug" : articleTitle}
            >
                {bugReportOpen && (
                    <BugReportForm onDone={closePanel} initialPage={bugReportPage} />
                )}

                {activeArticle && !bugReportOpen && (
                    <HelpArticleViewer slug={articleSlug} state={article} onRetry={article.reload} />
                )}
            </HelpPanel>
        </div>
    );
}