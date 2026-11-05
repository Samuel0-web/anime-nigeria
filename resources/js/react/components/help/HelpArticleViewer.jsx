import HelpFeedback from "./HelpFeedback";
import useReadingHeartbeat from "../../hooks/help/useReadingHeartbeat";

export default function HelpArticleViewer({ slug, state, onRetry }) {
    const ready = state.status === "ready" && Boolean(state.data?.article);
    useReadingHeartbeat(slug, ready);

    if (state.status === "loading") {
        return (
            <div className="akd-help-state" role="status">
                <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                <span>Loading&hellip;</span>
            </div>
        );
    }

    if (state.status === "missing") {
        return (
            <div className="akd-help-state">
                <i className="fa-solid fa-circle-info" aria-hidden="true" />
                <p>This article isn't available</p>
                <span>It may have been moved or is no longer published.</span>
            </div>
        );
    }

    if (!ready) {
        return (
            <div className="akd-help-state" role="alert">
                <i className="fa-solid fa-triangle-exclamation" aria-hidden="true" />
                <p>We couldn't load this article</p>
                <button type="button" className="akd-help-btn akd-help-btn--secondary" onClick={onRetry}>
                    Try again
                </button>
            </div>
        );
    }

    const { article, my_feedback: myFeedback } = state.data;

    return (
        <div className="akd-article">
            <p className="akd-article__category">{article.category?.name}</p>

            {article.description && (
                <p className="akd-article__description">{article.description}</p>
            )}

            <div className="akd-article__html"
                dangerouslySetInnerHTML={{ __html: article.content_html }}
            />

            <HelpFeedback key={article.slug} slug={article.slug} initial={myFeedback} />
        </div>
    );
}