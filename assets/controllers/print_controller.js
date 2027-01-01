import { Controller } from '@hotwired/stimulus';

/* Opens the browser's print dialog (printable schedule). */
export default class extends Controller {
    print() {
        window.print();
    }
}
