/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */
import { JoomlaEditor } from 'editor-api';
import JoomlaDialog from 'joomla.dialog';
import DraftRuntime from './drafts.es6.js';
import {
  capture, editorContents, formEditors, watch,
} from './form-state.es6.js';
import { compareDraft, restoreDraft } from './draft-compare.es6.js';
import {
  errorMessage, fromTemplate, messageArea, openDrafts,
} from './draft-dialog.es6.js';

/** Session storage key of the draft that a page hands to the form it submits to. */
const HANDOVER = 'plg_system_autosave.handover';

/**
 * Hand a draft to the next form: the draft restored by the reload task of the form, or the draft of a form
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

/** Session storage key of the drafts that the forms of new items keep in this browser tab, by context. */
const KEPT = 'plg_system_autosave.creation';

/** The number of drafts a browser tab keeps per context, as many as the server keeps drafts of a user. */
const KEPT_LIMIT = 64;

/**
 * Read the drafts of new items that this browser tab keeps, by context.
 *
 * @returns {Object}
 */
const keptByContext = () => {
  try {
    const value = JSON.parse(globalThis.sessionStorage.getItem(KEPT));
    return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
  } catch (error) {
    return {};
  }
};

/**
 * Remember the draft of a new item's form in this browser tab, once the form has kept values. The drafts of the
 * earlier pages of the tab stay remembered: a page that is shown again starts with its form as it opened, and the
 * work of each earlier page is in its own draft, which the tab offers again.
 *
 * @param {Object} configuration  The form configuration.
 */
const keep = (configuration) => {
  const kept = keptByContext();
  const drafts = Array.isArray(kept[configuration.context]) ? kept[configuration.context] : [];

  kept[configuration.context] = [...drafts.filter((id) => id !== configuration.draftId), configuration.draftId].slice(-KEPT_LIMIT);

  try {
    globalThis.sessionStorage.setItem(KEPT, JSON.stringify(kept));
  } catch (error) {
    // Without session storage a reload starts the new item fresh.
  }
};

/**
 * Get the drafts that the forms of new items kept in this browser tab, when the tab shows the form again: the page
 * is reloaded or restored, or opened from its own address. Joomla does that after the session expired: the
 * reloaded page shows the login form, and the login returns to the page (mod_login). A new form that is opened,
 * e.g. with New from the list, starts fresh, so it offers no draft.
 *
 * @param {Object} configuration  The form configuration.
 *
 * @returns {Array<string>}
 */
const keptDrafts = (configuration) => {
  try {
    const navigation = globalThis.performance.getEntriesByType('navigation')[0]?.type;
    const again = ['reload', 'back_forward'].includes(navigation) || globalThis.document.referrer === globalThis.location.href;
    const drafts = keptByContext()[configuration.context];

    if (!configuration.creating || !again || !Array.isArray(drafts)) {
      return [];
    }

    return drafts.filter((id) => typeof id === 'string').slice(-KEPT_LIMIT);
  } catch (error) {
    return [];
  }
};

/**
 * Autosave the whole edit form and offer its drafts for comparison, restore or discard.
 *
 * @param {HTMLFormElement} form           The edit form.
 * @param {Object}          configuration  The form configuration.
 */
const mountDraftForm = (form, configuration) => {
  const editors = JoomlaEditor;
  const ui = form.ownerDocument.getElementById(configuration.statusId);
  if (!ui?.matches('[data-draft-ui]')) return;
  // The status is in the page toolbar, or with the controls on a page without the toolbar.
  const bar = form.ownerDocument.getElementById(`${configuration.statusId}-status`);
  const nodes = (selector) => Array.from(new Set([...ui.querySelectorAll(selector), ...(bar ? bar.querySelectorAll(selector) : [])]));
  const node = (selector) => nodes(selector)[0];
  const disposers = [];
  let destroyed = false;
  let kept = false;
  let problem = null;
  let recovery = null;
  let recover = () => {};
  // Whether the drafts of other tabs or visits could not be detected yet.
  let undetected = false;

  /**
   * Report a state that needs attention once, as Joomla reports a problem: a warning in the system message area,
   * which is announced. Routine autosaves are silent. A problem that is over, e.g. once the server can be reached
   * again, is no longer reported.
   */
  const report = (state, code) => {
    // An autosave or a detection that runs does not end a problem; its result does.
    if (['detecting', 'dirty', 'preserving'].includes(state)) return;
    const key = ['offline', 'conflict', 'unavailable'].includes(state) && code !== 'disposed_form' ? `${state} ${code}` : null;
    if (problem?.key === key) return;
    if (problem?.alert?.isConnected) problem.alert.close();
    problem = null;
    if (!key) return;
    let text = errorMessage(code, 'UNAVAILABLE');
    if (state === 'offline') text = Joomla.Text._('PLG_SYSTEM_AUTOSAVE_DRAFT_ERROR_OFFLINE');
    if (state === 'conflict') text = errorMessage('base_revision_conflict');
    const area = messageArea(ui);
    Joomla.renderMessages({ warning: [text] }, area, true);
    problem = { key, alert: area.lastElementChild };
  };

  const render = ({ state, code }) => {
    if (state === 'preserved' && configuration.creating && !kept) {
      kept = true;
      keep(configuration);
    }
    // From the first change until it is autosaved, the status shows "Autosaving...": changes wait for a pause in
    // typing and are then autosaved. Both show the same element, so its spinner turns without interruption.
    const shown = state === 'dirty' ? 'preserving' : state;
    nodes('[data-draft-state]').forEach((element) => {
      element.hidden = element.dataset.draftState !== shown;
    });
    node('[data-draft-status]').setAttribute('aria-busy', String(['detecting', 'preserving'].includes(shown)));
    report(state, code);
    // A server that cannot be reached is tried again after the interval, and no more often.
    clearTimeout(recovery);
    if (state === 'offline') recovery = setTimeout(() => recover(), configuration.interval);
    // An autosave that reached the server also detects the drafts that could not be detected before, and the
    // offered drafts again when it removed drafts, e.g. a draft with the values that the browser restored into the
    // form when it went back to the page.
    else if (state === 'preserved' && (undetected || runtime.pruned)) recover();
  };

  if (!configuration.available) {
    render({ state: 'unavailable', code: configuration.errorCode });
    return;
  }

  const listen = (target, event, callback, options) => {
    target.addEventListener(event, callback, options);
    disposers.push(() => target.removeEventListener(event, callback, options));
  };

  // The form shows the values of a draft that the previous page handed to it: a restored draft, which the reload
  // task of the form shows, or the draft of the previous page, e.g. of a save that failed. The handed draft is removed
  // once this form keeps the values.
  const handed = takeOver(configuration);
  const source = configuration.unsaved ? handed?.draftId ?? null : null;
  // This form continues the work of that draft, so its values are unsaved. The edit form keeps showing the
  // session data until it is saved or closed, also when the page is reloaded; the work done since is then in the
  // draft of the previous page, which the form offers like any other draft. Without such work, that draft has the
  // values that the form shows, so it is not offered.
  const continued = source !== null;
  const read = () => capture(form, editors);
  // The form as rendered.
  let initial = read();
  let last = JSON.stringify(initial);
  const runtime = new DraftRuntime({
    configuration: { ...configuration, keptDrafts: keptDrafts(configuration) },
    capture: read,
    baseline: () => {
      settleEditors();
      return continued ? null : initial;
    },
    onState: render,
  });

  /**
   * Editors rewrite their content when they start, e.g. an empty editor reports nothing where its textarea
   * held whitespace. The content an editor first reports is the content the form opened with, unless the
   * user already works in that editor.
   */
  const started = new Set();
  const settleEditors = () => {
    const active = editors?.getActive?.()?.getId?.();
    editorContents(form, editors).forEach((content, name) => {
      if (started.has(name)) return;
      started.add(name);
      if (continued || form.elements.namedItem(name)?.id === active) return;
      initial = initial.map(([field, value]) => [field, field === name ? content : value]);
    });
  };
  const check = () => {
    if (destroyed) return;
    settleEditors();
    const key = JSON.stringify(read());
    if (key === last) return;
    last = key;
    // Values that are back to how the form opened, before anything was kept, need no autosave.
    if (!continued && !runtime.mayHaveDraft && !runtime.pending && key === JSON.stringify(initial)) return;
    runtime.changed();
  };
  disposers.push(watch(form, check));

  // A choice in a list, a checkbox or a switch, a text field that is left, or the editor that is left finishes
  // a change, so it is autosaved soon, without waiting for a pause in typing.
  const finished = () => {
    check();
    runtime.finished();
  };
  listen(form, 'change', finished);
  listen(form, 'focusout', finished);

  // A hidden page can be frozen or closed without notice, so its changes are autosaved at once.
  listen(form.ownerDocument, 'visibilitychange', () => {
    if (form.ownerDocument.visibilityState === 'hidden') {
      check();
      runtime.hide();
    } else {
      runtime.show();
    }
  });

  // The editor API announces no start of an editor, so the form looks for its started editors while it opens.
  let editorChecks = 0;
  const awaitEditors = () => {
    if (destroyed) return;
    settleEditors();
    editorChecks += 1;
    const fields = formEditors(form, editors).map(([element]) => element);
    const waiting = !fields.length || fields.some((element) => !started.has(element.name));
    if (waiting && editorChecks < 50) setTimeout(awaitEditors, 200);
  };
  awaitEditors();

  // Joomla.submitform produces a submit event. The save closes this draft, which the request names.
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
  // The alert offers drafts when an item is opened. A form that continues a restored draft, or the draft of
  // a save that failed, is that work, so it offers none.
  let dismissed = continued;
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
    // Autosave counts changes only after the editors have started, so an untouched form is not an edited one.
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
      time.dateTime = latest.modified;
      time.textContent = latest.modified_label;
    });
  };

  // One detection runs at a time, so an older result cannot replace a newer one. A detection that is asked for
  // while one runs gets the result of that one.
  let detection = null;
  const refresh = () => {
    detection ??= (async () => {
      let result;
      try {
        result = await runtime.candidates();
        undetected = false;
      } catch (error) {
        undetected = true;
        throw error;
      }
      if (destroyed) return;
      candidates = result.candidates.filter((candidate) => candidate.draft_id !== source);
      showAlert();
    })().finally(() => {
      detection = null;
    });
    return detection;
  };

  alertActions.review = () => {
    if (dialog || !candidates.length) return;
    dialog = openDrafts({
      ui,
      entries: candidates.map((candidate) => ({
        id: candidate.draft_id,
        updated: candidate.modified,
        updatedLabel: candidate.modified_label,
        expires: candidate.expires,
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
      Joomla.renderMessages({ error: [errorMessage(error.code)] }, undefined, true);
      // Show the drafts that are left.
      refresh().catch(() => {});
    } finally {
      button.disabled = false;
    }
  };

  // A failed autosave, or the detection of drafts, is tried again without the user: after the interval and when the
  // browser is back online. A failure that the server reported, e.g. an expired session, is not tried again.
  recover = () => {
    if (destroyed) return;
    if (runtime.submitting) {
      if (runtime.state === 'offline') recovery = setTimeout(() => recover(), configuration.interval);
    } else if (runtime.state === 'offline' && runtime.failed) {
      runtime.retry();
    } else if (undetected || (runtime.pruned && candidates.length)) {
      refresh().catch(() => {
        // Detection shows its own status.
      });
    }
  };
  listen(globalThis.window, 'online', () => recover());

  if (continued) {
    runtime.changed();
  }

  if (source) {
    // Confirm the restore as Joomla confirms a restored version. A failed save shows its own message.
    if (handed.restored) {
      Joomla.renderMessages({ message: [Joomla.Text._('PLG_SYSTEM_AUTOSAVE_RESTORED')] }, undefined, true);
    }
    // Remove the handed draft only after its values are preserved in this form's draft. A restored draft is
    // discarded, as Discard does: if its form is still open in another tab, that tab reports that its autosave has
    // expired. The draft of the previous page is closed, as a save closes it: that page is gone, but an autosave that
    // it sent as it was left can still arrive, and is refused.
    runtime.flush()
      .then((preserved) => {
        if (!preserved) return null;
        return handed.restored ? runtime.discard(source) : runtime.close(source);
      })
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
    // Also stops a recovery that is waiting.
    render({ state: 'unavailable', code: 'disposed_form' });
    removeMetadata();
    nodes('[data-draft-action]').forEach((button) => { button.disabled = true; });
    destroyed = true;
    if (dialog) dialog.close();
    removeAlert();
    runtime.destroy();
    disposers.forEach((stop) => stop());
  };

  // The page is left: closed, reloaded or replaced. The browser hides it only after pagehide, when the form is
  // disposed, so changes that are not autosaved yet are sent now, with a request that outlives the page.
  listen(globalThis.window, 'pagehide', (event) => {
    check();
    const autosaving = runtime.pending || runtime.inFlight;
    // The page will not show that its last values are autosaved, so this browser tab keeps the draft now.
    if (autosaving && configuration.creating && !kept) keep(configuration);
    // The reload task of the form shows this form again with its values, e.g. after the field type or the category
    // changed, as a failed save does. That form continues the draft of this page.
    if ((autosaving || runtime.lastPreserved) && form.elements.namedItem('task')?.value === configuration.reloadTask) {
      handOver(configuration, configuration.draftId, false);
    }
    runtime.leave();
    if (event.persisted) {
      // A page restored from the browser cache has stopped autosaving, and its access may have expired. Load the
      // form again.
      globalThis.window.addEventListener('pageshow', (restoredPage) => {
        if (restoredPage.persisted) globalThis.window.location.reload();
      }, { once: true });
    }
    dispose();
  });
};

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
