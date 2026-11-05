import { useState } from "react";
import { sendFeedback } from "../../utils/help/helpApi";

const MAX_COMMENT = 1000;
const GENERIC = "We couldn't save your feedback. Please try again.";

export default function HelpFeedback({ slug, initial }) {
    const [vote, setVote] = useState(initial ? (initial.helpful ? "yes" : "no") : null);
    const [comment, setComment] = useState(initial?.comment ?? "");
    const [commentSent, setCommentSent] = useState(Boolean(initial && !initial.helpful && initial.comment));
    const [pending, setPending] = useState(false);
    const [error, setError] = useState("");

    const submit = async (helpful, text, apply) => {
        if (pending) return;

        const before = { vote, commentSent };
        apply();
        setPending(true);
        setError("");

        try {
            const result = await sendFeedback(slug, { helpful, comment: text });

            if (result.success === false) {
                throw new Error(Object.values(result.errors ?? {})[0] ?? result.message ?? GENERIC);
            }

            const stored = result.feedback;
            setVote(stored.helpful ? "yes" : "no");
            setCommentSent(!stored.helpful && Boolean(stored.comment));

            if (stored.helpful) setComment("");
        } catch (err) {
            setVote(before.vote);
            setCommentSent(before.commentSent);
            setError(err?.status === undefined ? err.message : (err.data?.message ?? GENERIC));
        } finally {
            setPending(false);
        }
    };

    const handleVote = (value) => {
        if (value === vote) return;

        submit(value === "yes", null, () => {
            setVote(value);
            setCommentSent(false);
        });
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        const text = comment.trim();
        if (!text) return;

        submit(false, text, () => {});
    };

    return (
        <div className="akd-help-feedback">
            <p className="akd-help-feedback__prompt">Was this article helpful?</p>

            <div className="akd-help-feedback__votes" role="group" aria-label="Was this article helpful?">
                <button type="button" disabled={pending}
                    className={`akd-help-feedback__vote${vote === "yes" ? " is-selected" : ""}`}
                    onClick={() => handleVote("yes")} aria-pressed={vote === "yes"}
                >
                    <i className="fa-solid fa-thumbs-up" aria-hidden="true" />
                    Yes
                </button>

                <button type="button" disabled={pending}
                    className={`akd-help-feedback__vote${vote === "no" ? " is-selected" : ""}`}
                    onClick={() => handleVote("no")} aria-pressed={vote === "no"}
                >
                    <i className="fa-solid fa-thumbs-down" aria-hidden="true" />
                    No
                </button>
            </div>

            {error && <p className="akd-help-feedback__error" role="alert">{error}</p>}

            {vote === "yes" && !error && (
                <p className="akd-help-feedback__thanks">Thanks for letting us know.</p>
            )}

            {vote === "no" && !commentSent && (
                <form className="akd-help-feedback__form" onSubmit={handleSubmit}>
                    <label htmlFor="help-feedback-comment">What could we improve? (optional)</label>

                    <textarea id="help-feedback-comment" value={comment} rows={3}
                        onChange={(event) => setComment(event.target.value.slice(0, MAX_COMMENT))}
                        placeholder="Tell us what was missing..." maxLength={MAX_COMMENT}
                    />

                    <button type="submit" className="akd-help-btn akd-help-btn--secondary"
                        disabled={pending || !comment.trim()}
                    >
                        {pending ? "Sending..." : "Submit feedback"}
                    </button>
                </form>
            )}

            {vote === "no" && commentSent && (
                <p className="akd-help-feedback__thanks">Thanks for the feedback.</p>
            )}
        </div>
    );
}