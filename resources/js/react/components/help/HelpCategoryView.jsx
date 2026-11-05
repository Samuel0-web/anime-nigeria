import { useEffect } from "react";
import HelpArticleRow from "./HelpArticleRow";
import useLoad from "../../hooks/help/useLoad";
import { fetchCategory } from "../../utils/help/helpApi";

export default function HelpCategoryView({ slug, onBack, onSelectArticle }) {
    const { status, data, reload } = useLoad((signal) => fetchCategory(slug, { signal }), [slug]);

    useEffect(() => {
        window.scrollTo(0, 120);
    }, [slug]);

    return (
        <section className="akd-help-category-view">
            <button type="button" className="akd-help-category-view__back" onClick={onBack}>
                <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                Help Centre
            </button>

            {status === "loading" && (
                <div className="akd-help-state" role="status">
                    <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                    <span>Loading&hellip;</span>
                </div>
            )}

            {status === "missing" && (
                <div className="akd-help-state">
                    <i className="fa-solid fa-circle-info" aria-hidden="true" />
                    <p>This category isn&rsquo;t available</p>
                </div>
            )}

            {status === "error" && (
                <div className="akd-help-state" role="alert">
                    <i className="fa-solid fa-triangle-exclamation" aria-hidden="true" />
                    <p>We couldn&rsquo;t load this category</p>
                    <button type="button" className="akd-help-btn akd-help-btn--secondary" onClick={reload}>
                        Try again
                    </button>
                </div>
            )}

            {status === "ready" && (
                <>
                    <h2 className="akd-help-category-view__title">{data.category.name}</h2>
                    <p className="akd-help-category-view__description">{data.category.description}</p>

                    <div className="akd-help-category-view__section">
                        <ul className="akd-help-category-view__list">
                            {data.articles.map((article) => (
                                <li key={article.slug}>
                                    <HelpArticleRow article={article} onSelect={onSelectArticle}
                                        showCategory={false}
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                </>
            )}
        </section>
    );
}