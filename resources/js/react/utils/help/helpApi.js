import { api } from "../../../modules/api";

const BASE = "/member/api/help";
const enc = encodeURIComponent;

export const fetchCategories = (options) => api(`${BASE}/categories`, options);
export const fetchCategory = (slug, options) => api(`${BASE}/categories/${enc(slug)}`, options);
export const fetchPopular = (options) => api(`${BASE}/popular`, options);
export const searchArticles = (query, options) => api(`${BASE}/search?q=${enc(query)}`, options);
export const fetchArticle = (slug, options) => api(`${BASE}/articles/${enc(slug)}`, options);
export const sendFeedback = (slug, body) =>
    api(`${BASE}/articles/${enc(slug)}/feedback`, { method: "POST", body });
export const sendReadBeat = (slug) =>
    api(`${BASE}/articles/${enc(slug)}/read`, { method: "POST", body: {} });