import { Controller } from '@hotwired/stimulus';
import * as L from 'leaflet';
import { trans } from '../translations.js';

/*
 * The map of the People page ("Map" view). Each person is a circle (no marker
 * image to serve); a bubble gives their name, address, roles and the link to
 * their record. The church is a cross. The page's filters (name, role) have
 * already chosen the people.
 */
const CROSS = '<svg viewBox="0 0 12 16" width="18" height="24" aria-hidden="true" focusable="false"><path d="M4.5 0h3v4.5H12v3H7.5V16h-3V7.5H0v-3h4.5z"/></svg>';

export default class extends Controller {
    static targets = ['canvas'];
    static values = { points: Array, church: Object, tiles: String, selected: String };

    connect() {
        if (!this.hasCanvasTarget) return;
        this.map = L.map(this.canvasTarget, { scrollWheelZoom: false });
        L.tileLayer(this.tilesValue, {
            maxZoom: 19,
            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        }).addTo(this.map);
        const colour = getComputedStyle(this.element).getPropertyValue('--g-brown').trim() || '#b84a17';
        this.circles = new Map();
        for (const p of this.pointsValue) {
            const circle = L.circleMarker([p.lat, p.lon], { radius: 8, color: '#fff', weight: 2, fillColor: colour, fillOpacity: 0.9 });
            circle.bindPopup(this.popup(p));
            circle.bindTooltip(p.name);
            circle.addTo(this.map);
            this.circles.set(String(p.id), circle);
        }
        const positions = [...this.circles.values()].map((c) => c.getLatLng());
        if (this.churchValue.lat !== undefined) {
            const church = L.marker([this.churchValue.lat, this.churchValue.lon], {
                icon: L.divIcon({ className: 'g-map__church', html: CROSS, iconSize: [18, 24], iconAnchor: [9, 12] }),
                title: trans('The church'),
                zIndexOffset: 1000,
            });
            const bubble = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = trans('The church');
            const address = document.createElement('div');
            address.textContent = this.churchValue.address;
            address.style.whiteSpace = 'pre-line';
            bubble.append(title, address);
            church.bindPopup(bubble);
            church.addTo(this.map);
            positions.push(church.getLatLng());
        }
        if (positions.length === 1) {
            this.map.setView(positions[0], 15);
        } else if (positions.length > 1) {
            this.map.fitBounds(L.latLngBounds(positions), { padding: [30, 30], maxZoom: 15 });
        }
        const chosen = this.circles.get(this.selectedValue);
        if (chosen) {
            this.map.setView(chosen.getLatLng(), 16);
            chosen.openPopup();
        }
    }

    disconnect() {
        this.map?.remove();
        this.map = null;
    }

    popup(p) {
        const div = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = p.name;
        div.append(name);
        if (p.address) {
            const address = document.createElement('div');
            address.textContent = p.address;
            div.append(address);
        }
        if (p.roles.length) {
            const roles = document.createElement('div');
            roles.textContent = p.roles.join(', ');
            roles.style.color = 'gray';
            div.append(roles);
        }
        const link = document.createElement('a');
        link.href = p.record;
        link.textContent = trans('See the record');
        div.append(link);
        return div;
    }

    show(event) {
        const chosen = this.circles.get(event.currentTarget.dataset.id);
        if (!chosen) return;
        this.map.setView(chosen.getLatLng(), 16);
        chosen.openPopup();
        this.canvasTarget.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}
