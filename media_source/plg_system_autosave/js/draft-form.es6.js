/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */
import { JoomlaEditor } from 'editor-api';
import JoomlaDialog from 'joomla.dialog';
import DraftRuntime from './drafts.es6.js';
import { capture, watch } from './form-state.es6.js';
import { compareDraft, restoreDraft } from './draft-compare.es6.js';
import {
  errorMessage, fromTemplate, messageArea, openDrafts,
} from './draft-dialog.es6.js';

/** Session storage key of the draft that a page hands to the form it submits to. */
const HANDOVER = 'plg_system_autosave.handover';

/**
 * Hand a draft to the next form: the draft restored by the native reload task, or the draft of a form
 * that is saved. When the save fails, Joomla shows the form again with its values, and that form continues the draft.
 *
 * @param {Object}  configuration  The form configuration.
 * @param {string}  draftId        The draft.
 * @param {boolean} restored       Whether the draft is restored, rather than saved.
 */
const handOver = (configuration, draftId, restored) => {
  try {
    globalThis.sessionStorage.setItem(HANDOVER, JSON.stringify({ context: configuration.context, draftId, restored }));
  } catch (error) {
    // Without session storage the draft stays available until it is saved, discarded or expires.
  }
};

/**
 * Take the draft that the previous page handed to this form, if any.
 *
 * @param {Object} configuration  The form configuration.
 *
 * @returns {Object|null} The draft ID and whether it was restored.
 */
const takeOver = (configuration) => {
  try {
    const value = JSON.parse(globalThis.sessionStorage.getItem(HANDOVER));
    globalThis.sessionStorage.removeItem(HANDOVER);
    return value?.context === configuration.context && typeof value.draftId === 'string' ? value : null;
  } catch (error) {
    return null;
  }
};

/** Session storage key of the draft that the form of a new item keeps in this browser tab. */
const KEPT = 'plg_system_autosave.creation';

/**
 * Remember the draft of a new item's form in this browser tab, once the form has kept values.
 *
 * @param {Object} configuration  The form configuration.
 */
const keep = (configuration) => {
  try {
    globalThis.sessionStorage.setItem(KEPT, JSON.stringify({ context: configuration.context, draftId: configuration.draftId }));
  } catch (error) {
    // Without session storage a reload starts the new item fresh.
  }
};

/**
 * Get the draft that the form of a new item kept in this browser tab, when the page is reloaded or restored.
 * A new form that is opened starts fresh, so it offers no draft.
 *
 * @param {Object} configuration  The form configuration.
 *
 * @returns {string|null}
 */
const keptDraft = (configuration) => {
  try {
    const navigation = globalThis.performance.getEntriesByType('navigation')[0]?.type;
    const value = JSON.parse(globalThis.sessionStorage.getItem(KEPT));
    const kept = configuration.creating && ['reload', 'back_forward'].includes(navigation) && value?.context === configuration.context;
    return kept && typeof value.draftId === 'string' ? value.draftId : null;
  } catch (error) {
    return null;
  }
};

/**
 * Autosave the whole edit form and offer its drafts for comparison, restore or discard.
 *
 * @param {HTMLFormElement} form           The edit form.
 * @param {Object}          configuration  The form configuration.
 * @param {Object}          editors        The Joomla editor API.
 *
 * @returns {Function} Stops autosaving the form.
 */
export default function mountDraftForm(form, configuration, editors = JoomlaEditor) {
  const ui = form.ownerDocument.getElementById(configuration.statusId);
  if (!ui?.matches('[data-draft-ui]')) return () => {};
  // The status is in the page toolbar, or with the controls on a page without the toolbar.
  const bar = form.ownerDocument.getElementById(`${configuration.statusId}-status`);
  const nodes = (selector) => Array.from(new Set([...ui.querySelectorAll(selector), ...(bar ? bar.querySelectorAll(selector) : [])]));
  const node = (selector) => nodes(selector)[0];
  const feedback = node('[data-draft-feedback]');
  const disposers = [];
  let destroyed = false;
  let announced = null;
  let kept = false;

  const render = ({ state, code }) => {
    if (state === 'preserved' && configuration.creating && !kept) {
      kept = true;
      keep(configuration);
    }
    nodes('[data-draft-error]').forEach((element) => {
      element.hidden = !element.dataset.draftError.split(' ').includes(code);
    });
    nodes('[data-draft-state]').forEach((element) => {
      element.hidden = element.dataset.draftState !== state;
    });
    node('[data-draft-status]').setAttribute('aria-busy', String(['detecting', 'dirty', 'preserving'].includes(state)));
    feedback.hidden = Array.from(feedback.children).every((element) => element.hidden);
    node('[data-draft-action="retry"]').hidden = state !== 'offline';
    // Routine autosaves are silent; a state that needs attention is announced once.
    const problem = ['offline', 'conflict', 'unavailable', 'discarded'].includes(state) && code !== 'disposed_form';
    const announcer = node('[data-draft-announce]');
    if (problem && announced !== state) {
      announcer.textContent = nodes(`[data-draft-state="${state}"]`)[0]?.textContent.trim() || '';
    } else if (!problem) {
      announcer.textContent = '';
    }
    announced = problem ? state : null;
  };

  if (!configuration.available) {
    render({ state: 'unavailable', code: configuration.errorCode });
    return () => {};
  }

  const listen = (target, event, callback, options) => {
    target.addEventListener(event, callback, options);
    disposers.push(() => target.removeEventListener(event, callback, options));
  };

  // The form shows the values of a draft that the previous page handed to it: a restored draft, which the native
  // reload task shows, or the draft of a save that failed. The handed draft is discarded once this form keeps the values.
  const handed = takeOver(configuration);
  const source = configuration.unsaved ? handed?.draftId ?? null : null;
  const read = () => capture(form, editors);
  // The form as rendered. A form that shows session data, after a failed save or a restore, is already unsaved.
  let initial = read();
  let last = JSON.stringify(initial);
  const runtime = new DraftRuntime({
    binding: { ...configuration, keptDraft: keptDraft(configuration) },
    capture: read,
    baseline: () => (configuration.unsaved ? null : initial),
    onState: render,
  });

  /**
   * Editors rewrite their content when they start. Until the user works in an editor,
   * a difference only in editor content is the editor starting, not unsaved work.
   */
  const editorNames = () => new Set(Object.values(editors?.instances || {})
    .map((editor) => form.ownerDocument.getElementById(editor.getId()))
    .filter((element) => element?.form === form && element.name)
    .map((element) => element.name));
  const withoutEditors = (pairs, names) => JSON.stringify(pairs.filter(([name]) => !names.has(name)));
  const check = () => {
    if (destroyed) return;
    let values;
    try {
      values = read();
    } catch (error) {
      runtime.blocked = true;
      runtime.stopTimers();
      runtime.status('unavailable', 'unsupported_controls');
      return;
    }
    const key = JSON.stringify(values);
    if (key === last) return;
    const names = editorNames();
    if (!configuration.unsaved && !runtime.lastPreserved && !editors?.getActive?.()
      && withoutEditors(values, names) === withoutEditors(initial, names)) {
      initial = values;
      last = key;
      return;
    }
    last = key;
    runtime.changed();
  };
  disposers.push(watch(form, check));

  // Joomla.submitform produces a native submit event. The save closes this draft, which the request names.
  const removeMetadata = () => form.querySelectorAll('[data-draft-metadata]').forEach((element) => element.remove());
  listen(form, 'submit', (event) => {
    removeMetadata();
    if (event.defaultPrevented || !configuration.saveTasks.includes(form.elements.namedItem('task')?.value)) return;
    const hidden = form.ownerDocument.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'autosave[draft_id]';
    hidden.value = configuration.draftId;
    hidden.setAttribute('data-draft-metadata', '');
    form.append(hidden);
    handOver(configuration, configuration.draftId, false);
    runtime.submit(true);
    // A submission that a later listener cancels keeps the form open, so autosave continues.
    setTimeout(() => {
      if (!destroyed && event.defaultPrevented) {
        removeMetadata();
        takeOver(configuration);
        runtime.submit(false);
      }
    }, 0);
  }, true);

  // The drafts of this item from other tabs or visits, newest first.
  let candidates = [];
  let alert = null;
  // The alert offers drafts when an item is opened. A form that already shows unsaved values from the
  // session, after a restore, a failed save or a reload of such a page, is that work, so it offers none.
  let dismissed = configuration.unsaved === true;
  let dialog = null;
  // The actions of the alert buttons, keyed by data-draft-action.
  const alertActions = {};

  const removeAlert = () => {
    const current = alert;
    alert = null;
    if (current?.isConnected) current.close();
  };

  const readDraft = async (sourceId) => {
    const result = await runtime.read(sourceId);
    return destroyed ? null : result;
  };

  // Restoring asks first only when it replaces edits in this form or newer saved values of the item.
  const restore = async (sourceId) => {
    const result = await readDraft(sourceId);
    if (!result) return;
    // The writer counts changes after editors have started, so an untouched form is not an edited one.
    const edited = configuration.unsaved || runtime.revision > 0;
    if ((result.conflict || edited) && !(await JoomlaDialog.confirm(
      Joomla.Text._(result.conflict ? 'PLG_SYSTEM_AUTOSAVE_RESTORE_CONFIRM_CONFLICT' : 'PLG_SYSTEM_AUTOSAVE_RESTORE_CONFIRM'),
      Joomla.Text._('PLG_SYSTEM_AUTOSAVE_RESTORE_CONFIRM_TITLE'),
    ))) return;
    if (destroyed) return;
    handOver(configuration, sourceId, true);
    restoreDraft(form, configuration.reloadTask, result.payload);
  };

  const compare = async (sourceId) => {
    const result = await readDraft(sourceId);
    return result ? compareDraft(form, read(), result.payload) : null;
  };

  /**
   * Show the drafts of this item in the system message area. Closing the alert hides it for this page view;
   * the drafts are kept until they are restored, discarded or expire.
   */
  const showAlert = () => {
    if (!candidates.length) {
      removeAlert();
      return;
    }
    if (dismissed) return;
    if (!alert) {
      const element = fromTemplate(ui, 'alert');
      element.addEventListener('joomla.alert.close', () => {
        if (alert === element) {
          dismissed = true;
          alert = null;
        }
      });
      element.addEventListener('click', (event) => {
        const button = event.target.closest('[data-draft-action]');
        if (button && !button.disabled && !destroyed) alertActions[button.dataset.draftAction]?.(button);
      });
      alert = element;
      messageArea(ui).append(element);
    }
    const [latest] = candidates;
    const type = latest.conflict ? 'warning' : 'info';
    const messages = new Set([candidates.length > 1 ? 'several' : 'one']);
    if (latest.conflict) messages.add('conflict');
    // The type icon and its hidden name, as Joomla.renderMessages shows them.
    const name = alert.querySelector('[data-draft-alert-type]');
    alert.setAttribute('type', type);
    alert.querySelector('[data-draft-alert-icon]').className = type;
    name.textContent = name.dataset[type];
    alert.querySelectorAll('[data-draft-alert-message]').forEach((element) => {
      element.hidden = !messages.has(element.dataset.draftAlertMessage);
    });
    alert.querySelectorAll('[data-draft-latest]').forEach((time) => {
      time.dateTime = latest.updated_at;
      time.textContent = latest.updated_label;
    });
  };

  const refresh = async () => {
    const result = await runtime.candidates();
    if (destroyed) return;
    candidates = result.candidates.filter((candidate) => candidate.draft_id !== source);
    showAlert();
  };

  alertActions.review = () => {
    if (dialog || !candidates.length) return;
    dialog = openDrafts({
      ui,
      entries: candidates.map((candidate) => ({
        id: candidate.draft_id,
        updated: candidate.updated_at,
        updatedLabel: candidate.updated_label,
        expires: candidate.expires_at,
        expiresLabel: candidate.expires_label,
      })),
      actions: { compare, restore, discard: (id) => runtime.discard(id) },
      onChange: (remaining) => {
        candidates = candidates.filter((candidate) => remaining.some((entry) => entry.id === candidate.draft_id));
        showAlert();
      },
      onClose: () => { dialog = null; },
    });
  };

  alertActions['discard-all'] = async (button) => {
    button.disabled = true;
    try {
      if (!(await JoomlaDialog.confirm(
        Joomla.Text._('PLG_SYSTEM_AUTOSAVE_DISCARD_CONFIRM_ALL'),
        Joomla.Text._('PLG_SYSTEM_AUTOSAVE_DISCARD_CONFIRM_TITLE'),
      )) || destroyed) return;
      const ids = candidates.map((candidate) => candidate.draft_id);
      await ids.reduce((previous, id) => previous.then(() => runtime.discard(id)), Promise.resolve());
      if (destroyed) return;
      candidates = [];
      removeAlert();
      Joomla.renderMessages({ message: [Joomla.Text._('PLG_SYSTEM_AUTOSAVE_DISCARDED')] }, undefined, true);
    } catch (error) {
      if (destroyed || error.name === 'AbortError') return;
      Joomla.renderMessages({ error: [errorMessage(ui, error.code)] }, undefined, true);
      // Show the drafts that are left.
      refresh().catch(() => {});
    } finally {
      button.disabled = false;
    }
  };

  const onRetry = async (event) => {
    const button = event.target.closest('[data-draft-action="retry"]');
    if (!button || button.disabled) return;
    button.disabled = true;
    try {
      if (runtime.failed || runtime.pending) await runtime.retry();
      else await refresh();
    } catch (error) {
      // Retry and detection show their own status.
    } finally {
      if (!destroyed) button.disabled = false;
    }
  };
  listen(ui, 'click', onRetry);
  if (bar && !ui.contains(bar)) listen(bar, 'click', onRetry);

  if (configuration.unsaved) {
    runtime.changed();
  }

  if (source) {
    // Confirm the restore as Joomla confirms a restored version. A failed save shows its own message.
    if (handed.restored) {
      Joomla.renderMessages({ message: [Joomla.Text._('PLG_SYSTEM_AUTOSAVE_RESTORED')] }, undefined, true);
    }
    // Discard the restored draft only after its values are preserved in this form's draft.
    runtime.flush()
      .then((preserved) => (preserved ? runtime.discard(source) : null))
      .then(() => (destroyed ? null : refresh()))
      .catch(() => {
        // The status shows a failed preservation; the restored draft stays available.
      });
  } else {
    refresh().catch(() => {
      // Detection owns its status.
    });
  }

  const dispose = () => {
    if (destroyed) return;
    render({ state: 'unavailable', code: 'disposed_form' });
    removeMetadata();
    nodes('[data-draft-action]').forEach((button) => { button.disabled = true; });
    destroyed = true;
    if (dialog) dialog.close();
    removeAlert();
    runtime.destroy();
    disposers.forEach((stop) => stop());
  };

  listen(globalThis.window, 'pagehide', (event) => {
    if (event.persisted) {
      // A cached document has an old writer and possibly expired access. Obtain a fresh native form.
      globalThis.window.addEventListener('pageshow', (restoredPage) => {
        if (restoredPage.persisted) globalThis.window.location.reload();
      }, { once: true });
    }
    dispose();
  });

  return dispose;
}

/**
 * Mount autosave on the edit form of the page. Every core edit layout names its form adminForm.
 */
const start = () => {
  const configuration = Joomla.getOptions('plg_system_autosave');
  const form = configuration ? document.querySelector(`form[name="${configuration.formId}"]`) : null;
  if (form) mountDraftForm(form, configuration);
};

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
else start();
