// Bouton « Choisir dans Google Drive » de la page Trimestres (Google Picker).
// Le fichier choisi devient accessible à germ (autorisation drive.file).
(function () {
  const bouton = document.getElementById('choisir-sheet');
  if (!bouton) return;
  const champ = document.getElementById('sheet-id');
  const etat = document.getElementById('sheet-nom');
  // Absent quand on relie un trimestre existant à un autre fichier.
  const libelle = bouton.form.querySelector('input[name="libelle"]');
  const relier = document.getElementById('relier');
  let chargement = null;

  function chargerLeSelecteur() {
    chargement ??= new Promise((ok, ko) => {
      const script = document.createElement('script');
      script.src = 'https://apis.google.com/js/api.js';
      script.onload = () => gapi.load('picker', { callback: ok, onerror: ko });
      script.onerror = () => ko(new Error('le script de Google ne se charge pas'));
      document.head.appendChild(script);
    });
    return chargement;
  }

  function choisi(donnees) {
    if (donnees.action !== google.picker.Action.PICKED) return;
    const fichier = donnees.docs[0];
    champ.value = fichier.id;
    etat.textContent = 'Choisi : ' + fichier.name;
    if (libelle && !libelle.value) libelle.value = fichier.name;
    relier.disabled = false;
  }

  bouton.addEventListener('click', async () => {
    bouton.disabled = true;
    etat.textContent = 'Ouverture de Google Drive…';
    try {
      const [reponse] = await Promise.all([
        fetch(bouton.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }),
        chargerLeSelecteur(),
      ]);
      const d = await reponse.json();
      if (!reponse.ok) throw new Error(d.erreur || 'erreur ' + reponse.status);
      const vue = new google.picker.DocsView(google.picker.ViewId.SPREADSHEETS).setMode(google.picker.DocsViewMode.LIST);
      new google.picker.PickerBuilder()
        .setLocale('fr')
        .setOAuthToken(d.jeton)
        .setDeveloperKey(d.cle)
        .setAppId(d.projet)
        // La clé API est limitée au site : Google compare cette origine.
        .setOrigin(window.location.protocol + '//' + window.location.host)
        .addView(vue)
        .setCallback(choisi)
        .build()
        .setVisible(true);
      etat.textContent = '';
    } catch (e) {
      etat.textContent = 'Google Drive n’a pas pu s’ouvrir : ' + e.message;
    } finally {
      bouton.disabled = false;
    }
  });
})();
