import HelpArticleRow from "./HelpArticleRow";

export default function HelpSearchResults({ query, results, loading, failed, onSelectArticle }) {
    return (
        <div className="akd-help-results" role="region" aria-label="Search results" aria-busy={loading}>
            <p className="akd-help-results__label">Search results</p>

            {failed ? (
                <div className="akd-help-results__empty">
                    <i className="fa-solid fa-triangle-exclamation" aria-hidden="true" />
                    <p>We couldn't search right now</p>
                    <span>Check your connection and try again.</span>
                </div>
            ) : loading && results.length === 0 ? (
                <div className="akd-help-results__empty" role="status">
                    <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                    <span>Searching&hellip;</span>
                </div>
            ) : results.length === 0 ? (
                <div className="akd-help-results__empty">
                    <i className="fa-solid fa-magnifying-glass" aria-hidden="true" />
                    <p>No articles found for &ldquo;{query}&rdquo;</p>
                    <span>Try a different search term or browse categories below.</span>
                </div>
            ) : (
                <ul className="akd-help-results__list">
                    {results.map((article) => (
                        <li key={article.slug}>
                            <HelpArticleRow article={article} onSelect={onSelectArticle} />
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}