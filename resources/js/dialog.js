// Thin wrappers around the app-wide AppDialog modal (public/assets/js/app-dialog.js, loaded by every layout).
// Each takes a message string or an options object ({ type, title, message, items, confirmText, cancelText, danger }).
// The native fallback only runs if a page somehow renders without the layout.
const asOptions = (o) => (o !== null && typeof o === 'object' ? o : { message: o == null ? '' : String(o) });

export function appAlert(options) {
    if (window.AppDialog) return window.AppDialog.alert(asOptions(options));
    window.alert(asOptions(options).message);
    return Promise.resolve();
}

export function appConfirm(options) {
    if (window.AppDialog) return window.AppDialog.confirm(asOptions(options));
    return Promise.resolve(window.confirm(asOptions(options).message));
}

export function appPrompt(options) {
    const o = asOptions(options);
    if (window.AppDialog) return window.AppDialog.prompt(o);
    return Promise.resolve(window.prompt(o.title || o.message, o.value || ''));
}

export const appError = (message, title) => appAlert({ type: 'error', message, title });
export const appSuccess = (message, title) => appAlert({ type: 'success', message, title });
export const appWarning = (message, title) => appAlert({ type: 'warning', message, title });
