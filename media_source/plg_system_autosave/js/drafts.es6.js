/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

/**
 * Compare two lists of form values.
 *
 * @param {Array<Array<string>>} left   The first values.
 * @param {Array<Array<string>>} right  The second values.
 *
 * @returns {boolean}
 */
const same = (left, right) => JSON.stringify(left) === JSON.stringify(right);

/** The errors after which the same values can be sent again. */
const RETRYABLE = ['transport_failure', 'service_unavailable', 'internal_error'];

/**
 * Send the draft requests of one edit form, one autosave at a time.
 */
export default class DraftRuntime {
  constructor({
    binding, capture, baseline = () => null, onState = () => {}, fetcher = (url, options) => globalThis.fetch(url, options),
    csrfToken = () => Joomla.getOptions('csrf.token'), debounce = 600, timeout = 15000, interval = binding.interval ?? 30000,
  }) {
    this.binding = binding;
    this.capture = capture;
    this.baseline = baseline;
    this.onState = onState;
    this.fetcher = fetcher;
    this.csrfToken = csrfToken;
    this.debounce = debounce;
    this.timeout = timeout;
    this.interval = interval;
    this.timer = null;
    this.deadlineTimer = null;
    this.dirtySince = null;
    this.acknowledged = null;
    this.lastPreserved = null;
    this.retired = false;
    this.submitting = false;
    this.revision = 0;
    this.pending = false;
    this.failed = null;
    this.inFlight = null;
    this.requests = new Set();
    this.destroyed = false;
    this.epoch = 0;
    this.blocked = false;
    this.state = 'clean';
    this.code = null;
  }

  status(state, code = null) {
    if (this.destroyed) return;
    this.code = code;
    this.state = state;
    this.onState({ state, code, lastPreserved: this.lastPreserved });
  }

  changed() {
    if (this.destroyed) return;
    this.revision += 1;
    this.pending = true;
    if (this.dirtySince === null) this.dirtySince = Date.now();
    if (this.blocked) return;
    this.status('dirty');
    this.schedule();
  }

  stopTimers() {
    clearTimeout(this.timer);
    clearTimeout(this.deadlineTimer);
    this.timer = null;
    this.deadlineTimer = null;
  }

  schedule() {
    if (this.destroyed || this.retired || this.submitting || this.blocked || this.inFlight || !this.pending) return;
    const due = () => { this.stopTimers(); this.flush(); };
    clearTimeout(this.timer);
    this.timer = setTimeout(due, this.debounce);
    if (this.deadlineTimer === null) {
      this.deadlineTimer = setTimeout(due, Math.max(0, this.interval - (Date.now() - this.dirtySince)));
    }
  }

  /**
   * Pause autosaving while the form is saved. The save closes this draft, so no later autosave is needed.
   *
   * @param {boolean} submitting  Whether the form is being saved, or false when the submission was cancelled.
   */
  submit(submitting) {
    if (this.destroyed) return;
    this.submitting = submitting;
    if (submitting) this.stopTimers();
    else this.schedule();
  }

  /**
   * Send one request to the draft endpoint.
   *
   * @param {string} operation  The operation, e.g. preserve.
   * @param {Object} data       The request.
   *
   * @returns {Promise<Object>} The data of the answer.
   */
  async request(operation, data) {
    if (this.destroyed) throw new DOMException('Disposed form', 'AbortError');
    const controller = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => { timedOut = true; controller.abort(); }, this.timeout);
    this.requests.add(controller);
    try {
      const url = new URL(this.binding.endpoint, globalThis.location.href);
      url.searchParams.set('task', `draft.${operation}`);
      const response = await this.fetcher(url.toString(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfToken() },
        body: JSON.stringify(data),
        signal: controller.signal,
      });
      const body = await response.json();
      if (!response.ok || body.success !== true) {
        throw Object.assign(new Error('Draft request failed'), { code: body.data?.code || 'service_unavailable' });
      }
      if (this.destroyed) throw new DOMException('Disposed form', 'AbortError');
      return body.data;
    } catch (error) {
      if (timedOut) throw Object.assign(new Error('Draft response timeout'), { code: 'transport_failure' });
      if (!error.code && error.name !== 'AbortError') error.code = 'transport_failure';
      throw error;
    } finally {
      clearTimeout(timer);
      this.requests.delete(controller);
    }
  }

  flush(retry = false) {
    if (this.destroyed || this.retired || this.inFlight || (this.blocked && !retry) || (!this.pending && !this.failed)) {
      return this.inFlight || Promise.resolve(false);
    }
    this.stopTimers();
    let snapshot;
    try {
      snapshot = retry && this.failed
        ? this.failed
        : { draft_id: this.binding.draftId, client_revision: this.revision, payload: this.capture() };
    } catch (error) {
      this.blocked = true;
      this.status('unavailable', 'unsupported_controls');
      return Promise.resolve(false);
    }
    if (snapshot.client_revision === this.revision) {
      this.pending = false;
      this.dirtySince = null;
    }
    if (!retry && this.acknowledged && same(snapshot.payload, this.acknowledged)) {
      this.status('preserved');
      return Promise.resolve(false);
    }
    // The values the form opened with are no unfinished work, for either new or existing items. When the edits
    // are undone, a stored draft would only repeat them, so it is removed instead.
    const initial = this.baseline();
    const undone = initial !== null && same(snapshot.payload, initial);
    if (undone && !this.lastPreserved && !this.failed) {
      this.status('clean');
      return Promise.resolve(false);
    }
    const { epoch } = this;
    this.status('preserving');
    this.inFlight = (async () => {
      try {
        const result = await (undone ? this.removeDraft() : this.request('preserve', snapshot));
        if (this.destroyed || epoch !== this.epoch) return false;
        this.failed = null;
        this.lastPreserved = undone ? null : result.updated_at;
        this.acknowledged = undone ? null : snapshot.payload;
        this.status(this.pending ? 'dirty' : (undone ? 'clean' : 'preserved'));
        return !undone;
      } catch (error) {
        // A save of the form ends this draft; the page is about to show the saved item.
        if (this.destroyed || epoch !== this.epoch || this.submitting) return false;
        this.failed = snapshot;
        this.blocked = true;
        const state = error.code === 'base_revision_conflict' ? 'conflict' : 'unavailable';
        this.status(RETRYABLE.includes(error.code) ? 'offline' : state, error.code);
        return false;
      } finally {
        this.inFlight = null;
        this.stopTimers();
        this.schedule();
      }
    })();
    return this.inFlight;
  }

  /**
   * Remove the stored draft of this form. The form keeps its draft ID, so a later edit stores it again.
   */
  async removeDraft() {
    try {
      await this.request('discard', { draft_id: this.binding.draftId });
    } catch (error) {
      // A draft that is not stored needs no removal.
      if (error.code !== 'draft_not_found') throw error;
    }
  }

  async candidates() {
    const { epoch, revision } = this;
    if (!this.pending && !this.inFlight && !this.failed && !this.blocked && !this.lastPreserved) {
      this.status('detecting');
    }
    try {
      const result = await this.request('detect', {
        draft_id: this.binding.draftId,
        ...(this.binding.keptDraft ? { source_id: this.binding.keptDraft } : {}),
      });
      if (this.destroyed || epoch !== this.epoch) throw new DOMException('Disposed detection', 'AbortError');
      if (result.conflict && revision === this.revision && !this.inFlight && !this.failed && !this.blocked) {
        this.blocked = true;
        this.status('conflict');
      } else if (this.state === 'detecting') {
        this.status('clean');
      }
      return result;
    } catch (error) {
      if (!this.destroyed && epoch === this.epoch && this.state === 'detecting') {
        this.status(RETRYABLE.includes(error.code) ? 'offline' : 'unavailable', error.code);
      }
      throw error;
    }
  }

  async read(sourceId) {
    return this.request('read', { draft_id: this.binding.draftId, source_id: sourceId });
  }

  async discard(id) {
    try {
      await this.request('discard', { draft_id: id });
    } catch (error) {
      // Missing and foreign IDs have the same response; an absent choice can be dismissed.
      if (error.code !== 'draft_not_found') throw error;
    }
    if (id === this.binding.draftId) {
      this.epoch += 1;
      this.blocked = true;
      this.pending = false;
      this.failed = null;
      this.retired = true;
      this.stopTimers();
      this.status('discarded');
    }
  }

  retry() {
    if (this.state !== 'offline') return Promise.resolve(false);
    this.blocked = false;
    return this.flush(true);
  }

  destroy() {
    if (this.destroyed) return;
    this.destroyed = true;
    this.epoch += 1;
    this.stopTimers();
    this.requests.forEach((controller) => controller.abort());
    this.requests.clear();
  }
}
