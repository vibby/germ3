/*
 * Les textes des contrôleurs, traduits par la page (templates/_textes_js.html.twig) : texte('Copier'),
 * texte('Choisi : %fichier%', { '%fichier%': nom }). Sans traduction, le texte français.
 */
const traductions = (() => {
    try {
        return JSON.parse(document.getElementById('textes-js')?.textContent || '{}');
    } catch {
        return {};
    }
})();

export function texte(cle, valeurs = {}) {
    let resultat = traductions[cle] ?? cle;
    for (const [nom, valeur] of Object.entries(valeurs)) {
        resultat = resultat.split(nom).join(String(valeur));
    }

    return resultat;
}
