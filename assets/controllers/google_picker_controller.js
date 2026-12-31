import { Controller } from '@hotwired/stimulus';
import { trans } from '../translations.js';

/*
 * « Choisir dans Google Drive » (Google Picker). Le fichier choisi devient
 * accessible à germ (autorisation drive.file) ; son identifiant va dans le champ caché.
 *   data-controller="google-picker" data-google-picker-url-value="…"
 *   targets : bouton, champ, etat, libelle (facultatif), envoi
 */
export default class extends Controller {
    static targets = ['button', 'field', 'status', 'label', 'submit'];
    static values = { url: String };

    loadGoogle() {
        this.constructor.chargement ??= new Promise((ok, ko) => {
            const script = document.createElement('script');
            script.src = 'https://apis.google.com/js/api.js';
            script.onload = () => gapi.load('picker', { callback: ok, onerror: ko });
            script.onerror = () => ko(new Error('le script de Google ne se charge pas'));
            document.head.appendChild(script);
        });

        return this.constructor.chargement;
    }

    async open() {
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = trans('Opening Google Drive…');
        try {
            const [reponse] = await Promise.all([
                fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }),
                this.loadGoogle(),
            ]);
            const d = await reponse.json();
            if (!reponse.ok) throw new Error(d.erreur || 'erreur ' + reponse.status);
            const vue = new google.picker.DocsView(google.picker.ViewId.SPREADSHEETS).setMode(google.picker.DocsViewMode.LIST);
            new google.picker.PickerBuilder()
                .setLocale('fr')
                .setOAuthToken(d.jeton)
                .setDeveloperKey(d.cle)
                .setAppId(d.projet)
                // La clé API peut être limitée au site : Google compare cette origine.
                .setOrigin(window.location.protocol + '//' + window.location.host)
                .addView(vue)
                .setCallback((donnees) => this.picked(donnees))
                .build()
                .setVisible(true);
            this.statusTarget.textContent = '';
        } catch (e) {
            this.statusTarget.textContent = trans('Google Drive could not open: %erreur%', { '%erreur%': e.message });
        } finally {
            this.buttonTarget.disabled = false;
        }
    }

    picked(donnees) {
        if (donnees.action !== google.picker.Action.PICKED) return;
        const fichier = donnees.docs[0];
        this.fieldTarget.value = fichier.id;
        this.statusTarget.textContent = trans('Chosen: %fichier%', { '%fichier%': fichier.name });
        if (this.hasLabelTarget && !this.labelTarget.value) this.labelTarget.value = fichier.name;
        this.submitTarget.disabled = false;
    }
}
