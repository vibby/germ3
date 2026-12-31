import { Controller } from '@hotwired/stimulus';
import { texte } from '../textes.js';

/*
 * « Choisir dans Google Drive » (Google Picker). Le fichier choisi devient
 * accessible à germ (autorisation drive.file) ; son identifiant va dans le champ caché.
 *   data-controller="selecteur-google" data-selecteur-google-url-value="…"
 *   targets : bouton, champ, etat, libelle (facultatif), envoi
 */
export default class extends Controller {
    static targets = ['bouton', 'champ', 'etat', 'libelle', 'envoi'];
    static values = { url: String };

    chargerGoogle() {
        this.constructor.chargement ??= new Promise((ok, ko) => {
            const script = document.createElement('script');
            script.src = 'https://apis.google.com/js/api.js';
            script.onload = () => gapi.load('picker', { callback: ok, onerror: ko });
            script.onerror = () => ko(new Error('le script de Google ne se charge pas'));
            document.head.appendChild(script);
        });

        return this.constructor.chargement;
    }

    async ouvrir() {
        this.boutonTarget.disabled = true;
        this.etatTarget.textContent = texte('Ouverture de Google Drive…');
        try {
            const [reponse] = await Promise.all([
                fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }),
                this.chargerGoogle(),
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
                .setCallback((donnees) => this.choisi(donnees))
                .build()
                .setVisible(true);
            this.etatTarget.textContent = '';
        } catch (e) {
            this.etatTarget.textContent = texte('Google Drive n’a pas pu s’ouvrir : %erreur%', { '%erreur%': e.message });
        } finally {
            this.boutonTarget.disabled = false;
        }
    }

    choisi(donnees) {
        if (donnees.action !== google.picker.Action.PICKED) return;
        const fichier = donnees.docs[0];
        this.champTarget.value = fichier.id;
        this.etatTarget.textContent = texte('Choisi : %fichier%', { '%fichier%': fichier.name });
        if (this.hasLibelleTarget && !this.libelleTarget.value) this.libelleTarget.value = fichier.name;
        this.envoiTarget.disabled = false;
    }
}
