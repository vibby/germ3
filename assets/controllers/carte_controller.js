import { Controller } from '@hotwired/stimulus';
import * as L from 'leaflet';

/*
 * La carte des personnes. Chaque personne est un cercle (pas d'image de
 * marqueur à servir) ; une bulle donne son nom, son adresse, ses rôles et le
 * lien vers sa fiche. Le sélecteur de rôle filtre les cercles et la liste.
 */
export default class extends Controller {
    static targets = ['fond', 'role', 'compte', 'item'];
    static values = { points: Array, tuiles: String, choisi: String };

    connect() {
        if (!this.hasFondTarget || this.pointsValue.length === 0) return;
        this.carte = L.map(this.fondTarget, { scrollWheelZoom: false });
        L.tileLayer(this.tuilesValue, {
            maxZoom: 19,
            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        }).addTo(this.carte);
        const couleur = getComputedStyle(this.element).getPropertyValue('--g-brun').trim() || '#b84a17';
        this.cercles = new Map();
        for (const p of this.pointsValue) {
            const cercle = L.circleMarker([p.lat, p.lon], { radius: 8, color: '#fff', weight: 2, fillColor: couleur, fillOpacity: 0.9 });
            cercle.bindPopup(this.bulle(p));
            cercle.bindTooltip(p.nom);
            cercle.addTo(this.carte);
            this.cercles.set(String(p.id), { cercle, point: p });
        }
        this.cadrer();
        const choisi = this.cercles.get(this.choisiValue);
        if (choisi) {
            this.carte.setView(choisi.cercle.getLatLng(), 16);
            choisi.cercle.openPopup();
        }
    }

    disconnect() {
        this.carte?.remove();
        this.carte = null;
    }

    bulle(p) {
        const div = document.createElement('div');
        const nom = document.createElement('strong');
        nom.textContent = p.nom;
        div.append(nom);
        if (p.adresse) {
            const adresse = document.createElement('div');
            adresse.textContent = p.adresse;
            adresse.style.whiteSpace = 'pre-line';
            div.append(adresse);
        }
        if (p.roles.length) {
            const roles = document.createElement('div');
            roles.textContent = p.roles.join(', ');
            roles.style.color = 'gray';
            div.append(roles);
        }
        const lien = document.createElement('a');
        lien.href = p.fiche;
        lien.textContent = 'Voir la fiche';
        div.append(lien);
        return div;
    }

    visibles() {
        const role = this.hasRoleTarget ? this.roleTarget.value : '';
        return [...this.cercles.values()].filter(({ point }) => role === '' || point.roles.includes(role));
    }

    cadrer() {
        const visibles = this.visibles();
        if (visibles.length === 0) return;
        if (visibles.length === 1) {
            this.carte.setView(visibles[0].cercle.getLatLng(), 15);
            return;
        }
        this.carte.fitBounds(L.latLngBounds(visibles.map(({ cercle }) => cercle.getLatLng())), { padding: [30, 30], maxZoom: 15 });
    }

    filtrer() {
        const visibles = new Set(this.visibles().map(({ point }) => String(point.id)));
        for (const [id, { cercle }] of this.cercles) {
            if (visibles.has(id)) cercle.addTo(this.carte); else cercle.remove();
        }
        const role = this.roleTarget.value;
        for (const item of this.itemTargets) {
            item.hidden = role !== '' && !JSON.parse(item.dataset.roles).includes(role);
        }
        if (this.hasCompteTarget) this.compteTarget.textContent = `${visibles.size} personne${visibles.size > 1 ? 's' : ''}`;
        this.cadrer();
    }

    montrer(event) {
        const choisi = this.cercles.get(event.currentTarget.dataset.id);
        if (!choisi) return;
        if (!this.carte.hasLayer(choisi.cercle)) choisi.cercle.addTo(this.carte);
        this.carte.setView(choisi.cercle.getLatLng(), 16);
        choisi.cercle.openPopup();
        this.fondTarget.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}
