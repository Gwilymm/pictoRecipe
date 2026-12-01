import { Controller } from '@hotwired/stimulus';

// Recette importée pas encore enregistrée : confirmation avant de l'abandonner,
// et alerte du navigateur si la page est quittée autrement.
export default class extends Controller {
	static targets = [ 'dialog' ];

	connect() {
		this.warn = (event) => {
			event.preventDefault();
			event.returnValue = '';
		};
		this.save = () => this.disarm();
		window.addEventListener('beforeunload', this.warn);
		this.element.addEventListener('submit', this.save);
	}

	disconnect() {
		this.disarm();
		this.element.removeEventListener('submit', this.save);
	}

	ask() {
		this.dialogTarget.showModal();
	}

	keep() {
		this.dialogTarget.close();
	}

	// Abandon confirmé : le lien suit son cours sans seconde alerte
	leave() {
		this.disarm();
	}

	disarm() {
		window.removeEventListener('beforeunload', this.warn);
	}
}
