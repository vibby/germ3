import { Controller } from '@hotwired/stimulus';
import * as L from 'leaflet';
import { trans } from '../translations.js';

/*
 * La carte de la page Personnes (présentation « Carte »). Chaque personne est
 * un cercle (pas d'image de marqueur à servir) ; une bulle donne son nom, son
 * adresse, ses rôles et le lien vers sa fiche. L'église est une croix. Les
 * filtres de la page (nom, rôle) ont déjà choisi les personnes.
 */
const CROIX = '<svg viewBox="0 0 12 16" width="18" height="24" aria-hidden="true" focusable="false"><path d="M4.5 0h3v4.5H12v3H7.5V16h-3V7.5H0v-3h4.5z"/></svg>';

export default class extends Controller {
    static targets = ['canvas'];
    static values = { points: Array, church: Object, tiles: String, selected: String };

    connect() {
        if (!this.hasCanvasTarget) return;
        this.carte = L.map(this.canvasTarget, { scrollWheelZoom: false });
        L.tileLayer(this.tilesValue, {
            maxZoom: 19,
            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        }).addTo(this.carte);
        const couleur = getComputedStyle(this.element).getPropertyValue('--g-brown').trim() || '#b84a17';
        this.cercles = new Map();
        for (const p of this.pointsValue) {
            const cercle = L.circleMarker([p.lat, p.lon], { radius: 8, color: '#fff', weight: 2, fillColor: couleur, fillOpacity: 0.9 });
            cercle.bindPopup(this.popup(p));
            cercle.bindTooltip(p.name);
            cercle.addTo(this.carte);
            this.cercles.set(String(p.id), cercle);
        }
        const positions = [...this.cercles.values()].map((c) => c.getLatLng());
        if (this.churchValue.lat !== undefined) {
            const eglise = L.marker([this.churchValue.lat, this.churchValue.lon], {
                icon: L.divIcon({ className: 'g-map__church', html: CROIX, iconSize: [18, 24], iconAnchor: [9, 12] }),
                title: trans('The church'),
                zIndexOffset: 1000,
            });
            const bulle = document.createElement('div');
            const titre = document.createElement('strong');
            titre.textContent = trans('The church');
            const adresse = document.createElement('div');
            adresse.textContent = this.churchValue.address;
            adresse.style.whiteSpace = 'pre-line';
            bulle.append(titre, adresse);
            eglise.bindPopup(bulle);
            eglise.addTo(this.carte);
            positions.push(eglise.getLatLng());
        }
        if (positions.length === 1) {
            this.carte.setView(positions[0], 15);
        } else if (positions.length > 1) {
            this.carte.fitBounds(L.latLngBounds(positions), { padding: [30, 30], maxZoom: 15 });
        }
        const choisi = this.cercles.get(this.selectedValue);
        if (choisi) {
            this.carte.setView(choisi.getLatLng(), 16);
            choisi.openPopup();
        }
    }

    disconnect() {
        this.carte?.remove();
        this.carte = null;
    }

    popup(p) {
        const div = document.createElement('div');
        const nom = document.createElement('strong');
        nom.textContent = p.name;
        div.append(nom);
        if (p.address) {
            const adresse = document.createElement('div');
            adresse.textContent = p.address;
            div.append(adresse);
        }
        if (p.roles.length) {
            const roles = document.createElement('div');
            roles.textContent = p.roles.join(', ');
            roles.style.color = 'gray';
            div.append(roles);
        }
        const lien = document.createElement('a');
        lien.href = p.record;
        lien.textContent = trans('See the record');
        div.append(lien);
        return div;
    }

    show(event) {
        const choisi = this.cercles.get(event.currentTarget.dataset.id);
        if (!choisi) return;
        this.carte.setView(choisi.getLatLng(), 16);
        choisi.openPopup();
        this.canvasTarget.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}
