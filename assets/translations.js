/*
 * Les textes des contrôleurs, traduits par la page (templates/_js_translations.html.twig) : trans('Copy'),
 * trans('Chosen: %fichier%', { '%fichier%': nom }). Sans traduction, la clé anglaise.
 */
const translations = (() => {
    try {
        return JSON.parse(document.getElementById('js-translations')?.textContent || '{}');
    } catch {
        return {};
    }
})();

export function trans(key, parameters = {}) {
    let result = translations[key] ?? key;
    for (const [name, value] of Object.entries(parameters)) {
        result = result.split(name).join(String(value));
    }

    return result;
}
