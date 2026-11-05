export default function HelpCategories({ state, onSelectCategory }) {
    const { status, data, reload } = state;

    if (status === "loading") {
        return (
            <div className="akd-help-state" role="status">
                <i className="fa-solid fa-spinner fa-spin" aria-hidden="true" />
                <span>Loading&hellip;</span>
            </div>
        );
    }

    if (status !== "ready") {
        return (
            <div className="akd-help-state" role="alert">
                <i className="fa-solid fa-triangle-exclamation" aria-hidden="true" />
                <p>We couldn't load the Help Centre</p>
                <button type="button" className="akd-help-btn akd-help-btn--secondary" onClick={reload}>
                    Try again
                </button>
            </div>
        );
    }

    const categories = data?.items ?? [];

    if (categories.length === 0) {
        return (
            <div className="akd-help-state">
                <i className="fa-solid fa-book-open" aria-hidden="true" />
                <p>No help articles have been published yet</p>
                <span>Check back soon, or use Contact or Report a Bug below.</span>
            </div>
        );
    }

    return (
        <section className="akd-help-categories">
            <h2 className="akd-help-section-title">Browse by category</h2>
            <div className="akd-help-categories__grid">
                {categories.map((category) => (
                    <button key={category.slug} type="button" className="akd-help-category-card"
                        onClick={() => onSelectCategory(category.slug)}
                    >
                        <span className="akd-help-category-card__icon">
                            <i className={`fa-solid ${category.icon}`} aria-hidden="true" />
                        </span>

                        <span className="akd-help-category-card__name">{category.name}</span>

                        <span className="akd-help-category-card__description">
                            {category.description}
                        </span>

                        <span className="akd-help-category-card__count">
                            {category.count}&nbsp;{category.count === 1 ? "article" : "articles"}
                        </span>
                    </button>
                ))}
            </div>
        </section>
    );
}