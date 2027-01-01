import { Controller } from '@hotwired/stimulus';
import { trans } from '../translations.js';

/*
 * "Choose in Google Drive" (Google Picker). The chosen file becomes
 * accessible to germ (drive.file authorization); its id goes into the hidden field.
 *   data-controller="google-picker" data-google-picker-url-value="…"
 *   targets: button, field, status, label (optional), submit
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
            const [response] = await Promise.all([
                fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }),
                this.loadGoogle(),
            ]);
            const d = await response.json();
            if (!response.ok) throw new Error(d.erreur || 'erreur ' + response.status);
            const view = new google.picker.DocsView(google.picker.ViewId.SPREADSHEETS).setMode(google.picker.DocsViewMode.LIST);
            new google.picker.PickerBuilder()
                .setLocale('fr')
                .setOAuthToken(d.jeton)
                .setDeveloperKey(d.cle)
                .setAppId(d.projet)
                // The API key may be restricted to the site: Google compares this origin.
                .setOrigin(window.location.protocol + '//' + window.location.host)
                .addView(view)
                .setCallback((data) => this.picked(data))
                .build()
                .setVisible(true);
            this.statusTarget.textContent = '';
        } catch (e) {
            this.statusTarget.textContent = trans('Google Drive could not open: %error%', { '%error%': e.message });
        } finally {
            this.buttonTarget.disabled = false;
        }
    }

    picked(data) {
        if (data.action !== google.picker.Action.PICKED) return;
        const file = data.docs[0];
        this.fieldTarget.value = file.id;
        this.statusTarget.textContent = trans('Chosen: %file%', { '%file%': file.name });
        if (this.hasLabelTarget && !this.labelTarget.value) this.labelTarget.value = file.name;
        this.submitTarget.disabled = false;
    }
}
