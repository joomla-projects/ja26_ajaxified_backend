/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

/**
 * Read the jform values of a form as the name and value pairs the browser submits.
 *
 * Disabled controls and files are not part of a submitted form, so they are not read.
 * An editor's textarea is updated only when the form is submitted, so editor content
 * comes from the Joomla editor API, unless the editor is toggled off and its textarea is shown.
 *
 * @param {HTMLFormElement} form     The edit form.
 * @param {Object}          editors  The Joomla editor API.
 *
 * @returns {Array<Array<string>>}
 */
export function capture(form, editors) {
  const contents = {};

  Object.values(editors?.instances || {}).forEach((editor) => {
    const element = form.ownerDocument.getElementById(editor.getId());

    if (!element || element.form !== form || !element.name || element.offsetParent !== null) {
      return;
    }

    try {
      contents[element.name] = editor.getValue();
    } catch (error) {
      // Keep the textarea value when the editor cannot provide its content.
    }
  });

  const pairs = [];

  new FormData(form).forEach((value, name) => {
    if (typeof value !== 'string' || !name.startsWith('jform[')) {
      return;
    }

    pairs.push([name, typeof contents[name] === 'string' ? contents[name] : value]);
  });

  return pairs;
}

/**
 * Call back when the form may have changed.
 *
 * Form controls report changes with input and change events. Editors in an iframe do not,
 * so the callback also runs on a timer and when the page is hidden.
 *
 * @param {HTMLFormElement} form      The edit form.
 * @param {Function}        callback  Receives true when the user changed a form control.
 * @param {number}          interval  Milliseconds between timed checks.
 *
 * @returns {Function} Stops watching.
 */
export function watch(form, callback, interval = 5000) {
  const view = form.ownerDocument.defaultView;
  const changed = () => callback(true);
  const check = () => callback(false);
  const hidden = () => {
    if (form.ownerDocument.visibilityState === 'hidden') {
      callback(false);
    }
  };
  const timer = view.setInterval(check, interval);

  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  form.ownerDocument.addEventListener('visibilitychange', hidden);

  return () => {
    view.clearInterval(timer);
    form.removeEventListener('input', changed);
    form.removeEventListener('change', changed);
    form.ownerDocument.removeEventListener('visibilitychange', hidden);
  };
}
