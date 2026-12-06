/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

/**
 * The editors that show the content of their field.
 *
 * @type {WeakSet<Object>}
 */
const loaded = new WeakSet();

/**
 * Get the editors of a form with their fields, through JoomlaEditor.get() of the Joomla editor API. Any editor
 * that registers with the API under the ID of its form field is found, whatever the type of the field.
 *
 * @param {HTMLFormElement} form     The edit form.
 * @param {Object}          editors  The Joomla editor API.
 *
 * @returns {Array<Array>} Pairs of a field and its editor.
 */
export function formEditors(form, editors) {
  return Array.from(form.elements)
    .filter((element) => element.id && element.name)
    .map((element) => [element, editors?.get?.(element.id) || null])
    .filter(([, editor]) => editor);
}

/**
 * Read the content of the editors of a form that have started, by field name.
 *
 * An editor's field is updated only when the form is submitted, so editor content comes from the
 * Joomla editor API. An editor that runs hides its field: TinyMCE and CodeMirror hide their textarea with
 * display: none, and an editor may also keep its content in a hidden input. An editor that has not started yet,
 * or is toggled off and shows its field, is not read: its field holds the content, also on a tab that is not shown.
 * A toggled off TinyMCE still reports the content it had when it was hidden.
 * Editors register with the API before they load the content of their field, and report no content until then,
 * e.g. TinyMCE, so an editor that reports none while its field was rendered with content is still loading. The
 * rendered content is the field's default value: editors also write their own markup into the field, e.g. TinyMCE
 * writes <p><br data-mce-bogus="1"></p> for no content when the page is left, which is no content of the form.
 *
 * @param {HTMLFormElement} form     The edit form.
 * @param {Object}          editors  The Joomla editor API.
 *
 * @returns {Map<string, string>}
 */
export function editorContents(form, editors) {
  const contents = new Map();

  formEditors(form, editors).forEach(([element, editor]) => {
    if (element.type !== 'hidden' && element.style.display !== 'none') {
      return;
    }

    try {
      const content = editor.getValue();

      if (content !== '' || String(element.defaultValue ?? '').trim() === '') {
        loaded.add(editor);
      }

      if (loaded.has(editor)) {
        contents.set(element.name, content);
      }
    } catch (error) {
      // The editor has not started yet, so its field holds the content.
    }
  });

  return contents;
}

/**
 * Whether a form control holds a password. The password field of Joomla shows its value in a text input while
 * the user looks at it, so its input is also known by the password group around it.
 *
 * @param {Element} element  The form control.
 *
 * @returns {boolean}
 */
export function isPassword(element) {
  return element.type === 'password' || element.matches('.password-group input');
}

/**
 * Read the jform values of a form as the name and value pairs the browser submits.
 *
 * Disabled controls and files are not part of a submitted form, so they are not read. Passwords are never part of
 * a draft, so they are not read either.
 *
 * @param {HTMLFormElement} form     The edit form.
 * @param {Object}          editors  The Joomla editor API.
 *
 * @returns {Array<Array<string>>}
 */
export function capture(form, editors) {
  const contents = editorContents(form, editors);
  const pairs = [];
  const data = new FormData(form);

  Array.from(form.elements).filter(isPassword).forEach((element) => data.delete(element.name));

  data.forEach((value, name) => {
    if (typeof value !== 'string' || !name.startsWith('jform[')) {
      return;
    }

    pairs.push([name, contents.has(name) ? contents.get(name) : value]);
  });

  return pairs;
}

/**
 * Call back when the form may have changed.
 *
 * Form controls report changes with input and change events. Editors in an iframe do not,
 * so the callback also runs on a timer, as often as a pause in typing is autosaved: every second.
 *
 * @param {HTMLFormElement} form      The edit form.
 * @param {Function}        callback  Checks the form.
 * @param {number}          interval  Milliseconds between timed checks.
 *
 * @returns {Function} Stops watching.
 */
export function watch(form, callback, interval = 1000) {
  const view = form.ownerDocument.defaultView;
  const timer = view.setInterval(callback, interval);

  form.addEventListener('input', callback);
  form.addEventListener('change', callback);

  return () => {
    view.clearInterval(timer);
    form.removeEventListener('input', callback);
    form.removeEventListener('change', callback);
  };
}
