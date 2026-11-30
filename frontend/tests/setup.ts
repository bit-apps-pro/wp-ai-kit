import '@testing-library/jest-dom/vitest'

// jsdom has no modal dialogs: give the default Modal slot's <dialog> the open state it needs to be reachable.
if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
  HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement) { this.setAttribute('open', '') }
  HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}

// Screens keep "Show advanced settings" in localStorage: every test starts from a clean browser.
afterEach(() => { window.localStorage.clear() })
