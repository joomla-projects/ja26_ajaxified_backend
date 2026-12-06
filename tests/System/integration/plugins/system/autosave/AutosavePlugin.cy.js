/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

import DraftRuntime from '../../../../../../media_source/plg_system_autosave/js/drafts.es6.js';

describe('Test that the autosave system plugin', () => {
  let draftIds;
  // A page autosaves its last changes when it is left, which can be after its test ended. Those requests are
  // not waited for by the next test, and the drafts of the earlier tests are deleted again after each test.
  const allDraftIds = [];
  // Queries that put back the extension settings that a test changed.
  let restoreQueries;

  // Each page of an edit form has its own draft, which the tests delete.
  const rememberDraft = () => cy.window().then((win) => {
    const binding = win.Joomla.getOptions('plg_system_autosave');
    expect(binding.available).to.equal(true);
    expect(binding.draftId).to.match(/^[a-f0-9]{32}$/);
    draftIds.push(binding.draftId);
    allDraftIds.push(binding.draftId);
  });

  // A page that is left autosaves with a request that the browser completes after the page is gone, so Cypress may
  // not report it, e.g. in Chrome, or only seconds later. The stored draft is read instead, once the server has
  // written it, or has written what the test waits for.
  const storedDraft = (id, written = (rows) => rows.length > 0, attempts = 50) => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${id}'`)
    .then((rows) => {
      if (written(rows) || attempts === 1) return rows;
      // eslint-disable-next-line cypress/no-unnecessary-waiting -- Cypress does not retry a database query.
      return cy.wait(200, { log: false }).then(() => storedDraft(id, written, attempts - 1));
    });

  beforeEach(() => {
    draftIds = [];
    restoreQueries = [];
    cy.doAdministratorLogin();
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      const draftId = request.body?.draft_id;
      if (allDraftIds.includes(draftId) && !draftIds.includes(draftId)) return;
      const task = new URL(request.url).searchParams.get('task');
      if (task === 'draft.detect') request.alias = 'detectDraft';
      if (task === 'draft.preserve') request.alias = 'preserveDraft';
      if (task === 'draft.discard') request.alias = 'discardDraft';
      if (task === 'draft.close') request.alias = 'closeDraft';
    });
  });

  afterEach(() => {
    restoreQueries.forEach((query) => cy.task('queryDB', query));
    cy.task('queryDB', `DELETE FROM #__autosave_drafts WHERE draft_id IN ('${allDraftIds.join("','")}')`);
    cy.task('queryDB', "DELETE FROM #__content WHERE title IN ('Autosave fixture', 'Recovered autosave title', 'Recovered autosave title, continued')");
  });

  it('can autosave a changed form and show it in the toolbar', () => {
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.detect') {
        request.alias = 'detectDraft';
        request.continue((reply) => reply.setDelay(500));
      }
    });
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.success').should('equal', true);
    // An unchanged form shows no status; the status is at the end of the sticky page toolbar.
    cy.get('#subhead-container #plg-system-autosave-status [data-draft-state="clean"]').should(($state) => {
      expect($state).not.to.have.attr('hidden');
      expect($state.text().trim()).to.equal('');
    });
    cy.get('[data-draft-status]').should('have.attr', 'aria-busy', 'false');
    cy.get('[data-draft-status]').should('not.have.attr', 'aria-live');
    cy.get('[data-draft-status]').should('have.attr', 'title').and('contain', 'Use Save or Apply');
    // The controls are placed directly before the unchanged native form.
    cy.get('#plg-system-autosave').next().should('match', 'form[name="adminForm"]');
    cy.get('form[name="adminForm"] [data-draft-ui]').should('not.exist');
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.preserve') {
        request.alias = 'preserveDraft';
        request.continue((reply) => reply.setDelay(500));
      }
    });
    // From the first change until it is autosaved, the status shows "Autosaving...". The state is read once,
    // without retrying, so it is the state shown right after typing.
    const shownState = () => cy.get('#plg-system-autosave-status [data-draft-state]:not([hidden])')
      .then(($state) => $state.attr('data-draft-state'));
    cy.get('#jform_alias').type('autosave-status-fixture');
    shownState().should('equal', 'preserving');
    cy.get('[data-draft-state="preserving"]').should('be.visible').and('contain.text', 'Autosaving...');
    cy.get('[data-draft-status]').should('have.attr', 'aria-busy', 'true');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="preserved"]').should('be.visible').and('contain.text', 'Autosaved')
      .find('.icon-check').should('exist');
    cy.get('[data-draft-status]').should('have.attr', 'aria-busy', 'false');
    cy.get('#jform_alias').type('-continued');
    shownState().should('equal', 'preserving');
    cy.get('[data-draft-status]').should('have.attr', 'aria-busy', 'true');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="preserved"]').should('be.visible');
    // A routine autosave is not reported.
    cy.get('#system-message-container joomla-alert[type="warning"]').should('not.exist');
  });

  it('can recover when the server cannot be reached', () => {
    let detections = 0;
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.detect') {
        request.alias = 'detectDraft';
        detections += 1;
        if (detections <= 2) request.reply({ statusCode: 503, body: { success: false, data: { code: 'service_unavailable' } } });
      }
    });
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.statusCode').should('equal', 503);
    cy.get('[data-draft-state="offline"]').should('be.visible').and('contain.text', 'Not autosaved');
    cy.get('#plg-system-autosave-status button').should('not.exist');
    cy.get('#system-message-container joomla-alert[type="warning"]').should('have.length', 1)
      .and('contain.text', 'Autosave cannot reach the server');
    // Autosave tries again after its interval, or at once when the browser is back online. Each failure is
    // waited for on the page, as the request ends before the page has handled the answer.
    cy.window().trigger('online');
    cy.wait('@detectDraft').its('response.statusCode').should('equal', 503);
    cy.get('[data-draft-state="offline"]').should('be.visible');
    cy.get('#system-message-container joomla-alert[type="warning"]').should('have.length', 1);
    cy.window().trigger('online');
    cy.wait('@detectDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    cy.get('#system-message-container joomla-alert[type="warning"]').should('not.exist');
  });

  it('opens a new article form empty', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('[data-draft-alert]').should('not.exist');
    cy.get('#jform_alias').clear().type('autosave-independent-creation');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.clickToolbarButton('Cancel');
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
    cy.get('#jform_alias').should('have.value', '');
    cy.get('[data-draft-alert]').should('not.exist');
    // A form that is only shown stores no draft.
    cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id = '${draftIds[1]}'`))
      .then((rows) => expect(Number(rows[0].total)).to.equal(0));
  });

  it('can offer the unsaved new article after a reload of the tab', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_alias').clear().type('autosave-reload-creation');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('#system-message-container [data-draft-alert]').should('be.visible');
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('#system-message-container [data-draft-alert]').should('be.visible');
    cy.get('[data-draft-alert] [data-draft-action="review"]').click();
    cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
    cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'autosave-reload-creation');
    cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('#jform_alias').should('have.value', 'autosave-reload-creation');
    rememberDraft();
    // The restored form removes the restored draft, then detects the drafts.
    cy.wait('@discardDraft');
    cy.wait('@detectDraft');
    // A reload shows the restored values again, as the native form keeps them in the session. The draft that this
    // browser tab kept has these values, so it holds nothing to restore and is not offered.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').then(({ request, response }) => {
      expect(request.body.source_id).to.equal(draftIds[3]);
      expect(response.body.data.candidates).to.have.length(0);
    });
    cy.get('#jform_alias').should('have.value', 'autosave-reload-creation');
    cy.get('[data-draft-alert]').should('not.exist');
  });

  it('can offer the unsaved new article after the session expired and the user logged in again', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_alias').clear().type('autosave-expired-session');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // Without its session, the reloaded page shows the login form, as after the session expired. The login
    // returns to the page.
    cy.clearCookies();
    cy.reload();
    cy.get('#mod-login-username').type(Cypress.expose('username'));
    cy.get('#mod-login-password').type(Cypress.expose('password'), { log: false });
    cy.get('#btn-login-submit').click();
    cy.get('form[name="adminForm"] #jform_alias').should('have.value', '');
    rememberDraft();
    cy.wait('@detectDraft').then(({ request, response }) => {
      expect(request.body.source_id).to.equal(draftIds[0]);
      expect(response.body.data.candidates.map((candidate) => candidate.draft_id)).to.deep.equal([draftIds[0]]);
    });
    cy.get('#system-message-container [data-draft-alert]').should('be.visible');
  });

  it('can keep an unsaved new article without saving it', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.get('#jform_alias').clear().type('autosave-incomplete-draft');
    cy.wait('@preserveDraft').then(({ request, response }) => {
      expect(response.body.success).to.equal(true);
      // The draft keeps the whole form, as the name and value pairs the browser submits.
      const values = Object.fromEntries(request.body.payload);
      expect(values['jform[title]']).to.equal('');
      expect(values['jform[alias]']).to.equal('autosave-incomplete-draft');
      expect(values).to.have.property('jform[access]');
    });
    cy.task('queryDB', "SELECT COUNT(*) AS total FROM #__content WHERE alias = 'autosave-incomplete-draft'")
      .then((rows) => expect(Number(rows[0].total)).to.equal(0));
  });

  it('can restore a draft into the form, also after a reload', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      // The article is created without a version. A new installation keeps versions of articles.
      const versions = () => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__history WHERE item_id = 'com_content.article.${article.id}'`)
        .then((rows) => Number(rows[0].total));
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.reload();
      rememberDraft();
      cy.get('#jform_access').select('Special');
      // The unsaved changes are offered in the system message area, above the form.
      cy.get('#system-message-container [data-draft-alert]').should('be.visible').then((recovery) => {
        cy.get('#jform_title').then((title) => {
          expect(recovery[0].getBoundingClientRect().bottom).to.be.at.most(title[0].getBoundingClientRect().top);
        });
      });
      cy.get('#jform_title').should('have.value', 'Autosave fixture');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
      cy.get('joomla-dialog [data-draft-detail] table').find('tbody tr').should('have.length.greaterThan', 0);
      cy.get('#jform_title').should('have.value', 'Autosave fixture');
      cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
      // The confirmation is shown once the draft is read, as it says whether the item was saved since.
      cy.get('.joomla-dialog-confirm button[data-button-ok]').should('be.visible');
      cy.clickDialogConfirm(true);
      // The form that is left autosaves the access chosen meanwhile, and Cypress may not report the answer of that
      // request. So the restored form, which continues the restored draft, is checked on the page.
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('[data-draft-state="preserved"]').should('be.visible');
      rememberDraft();
      // The draft is the whole form, so its access replaces the access chosen after reopening.
      cy.get('#jform_access option:selected').should('have.text', 'Public');
      // A reload shows the restored values again, as the native form keeps them in the session. The work done
      // since is offered, newest first, and those older values are not autosaved as newer work.
      // The page is checked instead of the requests: earlier pages of this test sent requests that it did not wait for.
      cy.get('#jform_title').clear().type('Recovered autosave title, continued');
      cy.get('[data-draft-state="preserved"]', { timeout: 10000 }).should('be.visible');
      cy.reload();
      rememberDraft();
      cy.get('[data-draft-alert] [data-draft-action="review"]').should('be.visible');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.get('.joomla-dialog-confirm button[data-button-ok]').should('be.visible');
      cy.clickDialogConfirm(true);
      cy.get('#jform_title').should('have.value', 'Recovered autosave title, continued');
      rememberDraft();
      // The autosaves and restores never saved the article, so they created no version. Save creates one, as usual.
      versions().should('equal', 0);
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Article saved.');
      versions().should('equal', 1);
      cy.task('queryDB', `SELECT title FROM #__content WHERE id = ${article.id}`)
        .then((rows) => expect(rows[0].title).to.equal('Recovered autosave title, continued'));
      // Save closes the draft of the saved form. The form that was left for the first restore autosaved other
      // changes, the Special access, so its draft stays and is offered as made before the save.
      cy.then(() => cy.task('queryDB', `SELECT draft_id FROM #__autosave_drafts WHERE target_id = '${article.id}' AND saved = 0`))
        .then((rows) => expect(rows.map((row) => row.draft_id)).to.deep.equal([draftIds[1]]));
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      // The earlier pages of this test sent detections that it did not wait for, so the offer is checked on the page:
      // one draft, made before the save.
      cy.get('[data-draft-alert]').should('have.attr', 'type', 'warning');
      cy.get('[data-draft-alert] [data-draft-alert-message="one"]').should('be.visible');
      cy.get('[data-draft-alert] [data-draft-alert-message="conflict"]').should('be.visible');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title, continued');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('closes the draft of an article on Apply', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      cy.checkForSystemMessage('Article saved.');
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('[data-draft-alert]').should('not.exist');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.then(() => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
        .then((rows) => expect(rows[0].payload).to.equal(null));
      // Changes made after the save are offered when the article is opened again.
      cy.get('#jform_title').clear().type('Autosave fixture');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Cancel');
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('#system-message-container [data-draft-alert]').should('be.visible');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
      cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'Autosave fixture');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
    });
  });

  [false, true].forEach((creating) => {
    it(`closes the draft when ${creating ? 'a new' : 'an existing'} article edited in the editor is saved`, () => {
      const open = creating
        ? cy.visit('/administrator/index.php?option=com_content&task=article.add')
        : cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
            cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
          });
      open.then(() => {
        rememberDraft();
        cy.wait('@detectDraft');
        cy.get('#jform_title').clear().type('Autosave fixture');
        cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('not.be.empty')
          .then((body) => cy.wrap(body).clear().type('Canonical body saved through TinyMCE'));
        // Editor content sends no event to the form; the script notices it on its next timed check.
        cy.get('[data-draft-state="preserved"]', { timeout: 15000 }).should('be.visible');
        cy.clickToolbarButton('Save');
        cy.checkForSystemMessage('Article saved.');
        rememberDraft();
        cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
        cy.get('[data-draft-alert]').should('not.exist');
        cy.get('#jform_title').should('have.value', 'Autosave fixture');
        cy.then(() => cy.task('queryDB', `SELECT payload, saved FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
          .then((rows) => {
            expect(rows[0].payload).to.equal(null);
            expect(Number(rows[0].saved)).to.equal(1);
          });
        cy.get('#jform_articletext_ifr').its('0.contentDocument.body')
          .should('contain.text', 'Canonical body saved through TinyMCE')
          .then((body) => cy.wrap(body).clear().type('Later canonical body saved through TinyMCE'));
        cy.get('[data-draft-state="preserved"]', { timeout: 15000 }).should('be.visible');
        cy.clickToolbarButton('Save & Close');
        cy.checkForSystemMessage('Article saved.');
        cy.then(() => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[1]}'`))
          .then((rows) => expect(rows[0].payload).to.equal(null));
        cy.task('queryDB', "SELECT id, introtext FROM #__content WHERE title = 'Autosave fixture'")
          .then((rows) => {
            expect(rows).to.have.length(1);
            expect(rows[0].introtext).to.contain('Later canonical body saved through TinyMCE');
            cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${rows[0].id}`);
          });
        rememberDraft();
        cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
        cy.get('[data-draft-alert]').should('not.exist');
        cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
        cy.get('#jform_articletext_ifr').its('0.contentDocument.body')
          .should('contain.text', 'Later canonical body saved through TinyMCE');
      });
    });
  });

  it('keeps the unsaved changes of another tab when the article is saved', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      const edit = `/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`;
      // The first tab autosaves a change and is closed without saving.
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_metadesc').clear({ force: true }).type('Meta description of another tab', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      // The second tab changes another field and saves the article, without restoring the first tab's changes.
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Article saved.');
      cy.task('queryDB', `SELECT title, metadesc FROM #__content WHERE id = ${article.id}`)
        .then((rows) => expect(rows[0]).to.include({ title: 'Recovered autosave title', metadesc: '' }));
      // The changes of the first tab are still offered, as made before the save, and can be restored.
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('[data-draft-alert]').should('have.attr', 'type', 'warning')
        .find('[data-draft-alert-message="conflict"]').should('be.visible');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.get('.joomla-dialog-confirm button[data-button-ok]').should('be.visible');
      cy.clickDialogConfirm(true);
      cy.get('#jform_metadesc').should('have.value', 'Meta description of another tab');
      rememberDraft();
    });
  });

  it('continues the draft of a save that failed', () => {
    cy.db_createArticle({ title: 'Autosave fixture', alias: 'autosave-taken-alias' }).then(() => {
      cy.visit('/administrator/index.php?option=com_content&task=article.add');
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.get('#jform_alias').clear().type('autosave-taken-alias');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      // The save fails, and Joomla shows the form again with its values.
      cy.get('#system-message-container').should('contain.text', 'alias');
      rememberDraft();
      cy.get('#jform_alias').clear().type('autosave-free-alias');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      cy.checkForSystemMessage('Article saved.');
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id IN ('${draftIds.join("','")}') AND saved = 0`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
      cy.visit('/administrator/index.php?option=com_content&task=article.add');
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
      cy.get('[data-draft-alert]').should('not.exist');
    });
  });

  it('continues the draft when a change of the field type reloads the form', () => {
    cy.visit('/administrator/index.php?option=com_fields&task=field.add&context=com_content.article');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_title').type('Autosave fixture');
    // The native reload task shows the form of the new type with the values of the form, which continues the draft.
    cy.get('#jform_type').select('list');
    cy.wait('@closeDraft').its('response.body.success').should('equal', true);
    cy.wait('@detectDraft');
    rememberDraft();
    cy.get('#jform_type').should('have.value', 'list');
    cy.get('#jform_title').should('have.value', 'Autosave fixture');
    cy.get('[data-draft-state="preserved"]').should('be.visible');
    cy.get('[data-draft-alert]').should('not.exist');
    // The draft of the page before the change is closed, as a save closes it, so a late autosave of that page
    // cannot store it again.
    cy.then(() => cy.task('queryDB', `SELECT draft_id, payload, saved FROM #__autosave_drafts WHERE draft_id IN ('${draftIds[0]}', '${draftIds[1]}') ORDER BY saved`))
      .then((rows) => {
        expect(rows.map((row) => [row.draft_id, Number(row.saved)])).to.deep.equal([[draftIds[1], 0], [draftIds[0], 1]]);
        expect(rows[1].payload).to.equal(null);
        const values = Object.fromEntries(JSON.parse(rows[0].payload));
        expect(values['jform[title]']).to.equal('Autosave fixture');
        expect(values['jform[type]']).to.equal('list');
      });
    // A reload shows the values of the new type again, as the native form keeps them in the session. The draft of
    // the page before the reload has these values, so it holds nothing to restore and is not offered. It is kept, as
    // the reloaded form does not autosave the values it opened with.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
    cy.get('#jform_type').should('have.value', 'list');
    cy.get('[data-draft-alert]').should('not.exist');
    cy.then(() => cy.task('queryDB', `SELECT saved FROM #__autosave_drafts WHERE draft_id = '${draftIds[1]}'`))
      .then((rows) => expect(Number(rows[0].saved)).to.equal(0));
    cy.clickToolbarButton('Cancel');
  });

  it('keeps native saving available when autosave fails', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.preserve') {
        request.alias = 'unavailableDraft';
        request.reply({ statusCode: 503, body: { success: false, data: { code: 'service_unavailable' } } });
      }
    });
    cy.get('#jform_title').clear().type('Autosave fixture');
    cy.wait('@unavailableDraft');
    cy.get('[data-draft-state="offline"]').should('be.visible');
    cy.clickToolbarButton('Save & Close');
    cy.checkForSystemMessage('Article saved.');
    cy.task('queryDB', "SELECT COUNT(*) AS total FROM #__content WHERE title = 'Autosave fixture'")
      .then((rows) => expect(Number(rows[0].total)).to.equal(1));
  });

  it('can autosave the whole form, including other tabs and the editor', () => {
    cy.db_createArticle({ title: 'Autosave fixture', introtext: '<p>Saved body</p>' }).then((article) => {
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      // setValue() fires no DOM event; the editor content is read through the editor API when the form is captured.
      // TinyMCE ignores content that is set before it has loaded the content of its field.
      cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('contain.text', 'Saved body');
      cy.window().then((win) => {
        win.Joomla.editors.instances.jform_articletext.setValue('<p>Unsaved editor body</p>');
      });
      // The meta description is on the Publishing tab, which is not shown.
      cy.get('#jform_metadesc').clear({ force: true }).type('Unsaved meta description', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.get('[data-draft-state="preserved"]').should('be.visible');
      cy.reload();
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('#jform_metadesc').should('have.value', '');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
      cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'Unsaved meta description');
      cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
      // The native reload task shows the draft; nothing is saved until Save.
      cy.get('#jform_metadesc').should('have.value', 'Unsaved meta description');
      cy.window().its('Joomla.editors.instances.jform_articletext').invoke('getValue').should('contain', 'Unsaved editor body');
      cy.task('queryDB', `SELECT metadesc FROM #__content WHERE id = ${article.id}`).its('0.metadesc').should('equal', '');
      rememberDraft();
    });
  });

  it('does not autosave an untouched article', () => {
    cy.db_createArticle({ title: 'Autosave fixture', introtext: '<p>Saved body</p>' }).then((article) => {
      // A controlled clock runs the timed checks of the form at once; editors still start with their own timers.
      cy.clock(Date.now(), ['setInterval']);
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      // Ten timed checks: a change that was detected would mark the form as changed at once.
      cy.tick(10000);
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('can autosave the changes of a page that is left at once', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    // The page is reloaded before autosave waited for a pause in typing, so it autosaves as it is left.
    cy.get('#jform_alias').type('autosave-left-page');
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft');
    cy.then(() => storedDraft(draftIds[0])).then((rows) => {
      expect(rows).to.have.length(1);
      expect(Object.fromEntries(JSON.parse(rows[0].payload))['jform[alias]']).to.equal('autosave-left-page');
    });
    // This browser tab offers the kept draft of the new article when it is reloaded.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('[data-draft-alert] [data-draft-action="review"]').click();
    cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
    cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'autosave-left-page');
  });

  it('removes the draft when the changes are undone', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_title').type('Temporary title');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // The form waits for a pause in typing before the stored draft is removed.
    cy.get('#jform_title').clear();
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    cy.then(() => cy.task('queryDB', `SELECT payload, saved FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
      .then((rows) => {
        expect(rows[0].payload).to.equal(null);
        expect(Number(rows[0].saved)).to.equal(0);
      });
  });

  it('removes the draft when the changes are undone while they are autosaved and the page is left', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    // The server stores the edit, but its answer is held, so the page is left while the edit is autosaved.
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.preserve' && request.body?.client_revision === 1) {
        request.continue((response) => response.setDelay(10000));
      }
    });
    cy.get('#jform_title').type('Temporary title');
    cy.then(() => storedDraft(draftIds[0])).then((rows) => expect(rows[0].payload).to.contain('Temporary title'));
    cy.get('#jform_title').clear();
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft');
    // The page that is left sends the undo as a newer revision, which replaces the stored edit.
    cy.then(() => storedDraft(draftIds[0], (rows) => rows[0].payload === null)).then((rows) => expect(rows[0].payload).to.equal(null));
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
  });

  it('never autosaves a password and keeps the shown password on restore', () => {
    cy.task('queryDB', "SELECT extension_id, params FROM #__extensions WHERE name = 'plg_authentication_ldap'").then(([ldap]) => {
      restoreQueries.push(`UPDATE #__extensions SET params = '${ldap.params.replaceAll("'", "''")}' WHERE extension_id = ${ldap.extension_id}`);
      // The LDAP plugin keeps the password of its directory account, which its form shows as it was saved.
      cy.db_updateExtensionParameter('host', 'ldap.example.org', 'plg_authentication_ldap');
      cy.db_updateExtensionParameter('base_dn', 'dc=example,dc=org', 'plg_authentication_ldap');
      cy.db_updateExtensionParameter('search_string', 'uid=[search]', 'plg_authentication_ldap');
      cy.db_updateExtensionParameter('password', 'saved-ldap-fixture', 'plg_authentication_ldap');
      cy.visit(`/administrator/index.php?option=com_plugins&task=plugin.edit&extension_id=${ldap.extension_id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_params_password').should('have.value', 'saved-ldap-fixture').clear().type('typed-ldap-fixture');
      cy.get('#jform_params_host').clear().type('directory.example.org');
      cy.wait('@preserveDraft').then(({ request, response }) => {
        expect(response.body.success).to.equal(true);
        const values = Object.fromEntries(request.body.payload);
        expect(values['jform[params][host]']).to.equal('directory.example.org');
        expect(values).not.to.have.property('jform[params][password]');
      });
      cy.then(() => storedDraft(draftIds[0])).then((rows) => {
        expect(rows[0].payload).to.contain('directory.example.org').and.not.contain('ldap-fixture');
      });
      cy.reload();
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('#jform_params_password').should('have.value', 'saved-ldap-fixture');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
      cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'directory.example.org').and('not.contain.text', 'ldap-fixture');
      cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
      cy.get('#jform_params_host').should('have.value', 'directory.example.org');
      // A draft has no passwords, so the restored form keeps the password that the form showed, and Save keeps it.
      cy.get('#jform_params_password').should('have.value', 'saved-ldap-fixture');
      rememberDraft();
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Plugin saved.');
      cy.task('queryDB', `SELECT params FROM #__extensions WHERE extension_id = ${ldap.extension_id}`).then((rows) => {
        const params = JSON.parse(rows[0].params);
        expect(params.host).to.equal('directory.example.org');
        expect(params.password).to.equal('saved-ldap-fixture');
      });
    });
  });
});

// A page cannot choose in which order the server receives its autosaves, so the autosave runtime of the form is
// tested on its own, with requests that are answered in a chosen order, as the server answers them.
describe('Test that the autosave runtime', () => {
  let values;
  let requests;
  let runtime;
  const initial = [['jform[title]', 'Original']];

  // The server stores the newest revision and refuses an earlier one that arrives later.
  const answer = (request, stored) => (stored < request.data.client_revision
    ? request.resolve({ modified: `revision ${request.data.client_revision}` })
    : request.reject(Object.assign(new Error('Draft request failed'), { code: 'revision_conflict' })));

  beforeEach(() => {
    values = [['jform[title]', 'Edited']];
    requests = [];
    runtime = new DraftRuntime({
      binding: { draftId: 'draft', interval: 30000 },
      capture: () => values,
      baseline: () => initial,
      onState: () => {},
    });
    runtime.request = (operation, data) => new Promise((resolve, reject) => {
      requests.push({
        operation, data, resolve, reject,
      });
    });
  });

  afterEach(() => runtime.destroy());

  [true, false].forEach((undoFirst) => {
    it(`keeps an undo of a page that is left when the ${undoFirst ? 'undo' : 'edit'} arrives first`, async () => {
      runtime.changed();
      const edit = runtime.flush();
      // The edit is undone and the page is left before the edit is answered.
      values = initial;
      runtime.changed();
      runtime.leave();
      const undo = runtime.inFlight;

      expect(requests.map(({ operation, data }) => [operation, data.client_revision, data.payload]))
        .to.deep.equal([['preserve', 1, [['jform[title]', 'Edited']]], ['preserve', 2, null]]);

      if (undoFirst) {
        answer(requests[1], 0);
        await undo;
        answer(requests[0], 2);
        await edit;
      } else {
        answer(requests[0], 0);
        await edit;
        answer(requests[1], 1);
        await undo;
      }

      expect([runtime.state, runtime.failed, runtime.blocked, runtime.mayHaveDraft]).to.deep.equal(['clean', null, false, false]);

      // The next edit of the form is autosaved with a newer revision.
      runtime.show();
      values = [['jform[title]', 'Next edit']];
      runtime.changed();
      const next = runtime.flush();
      expect(requests[2].data).to.deep.equal({ draft_id: 'draft', client_revision: 3, payload: values });
      answer(requests[2], 2);
      expect(await next).to.equal(true);
    });
  });

  it('sends newer changes at once when the page is hidden during an autosave', async () => {
    runtime.changed();
    const edit = runtime.flush();
    values = [['jform[title]', 'Newer']];
    runtime.changed();
    runtime.hide();
    const newer = runtime.inFlight;

    expect(requests.map(({ data }) => [data.client_revision, data.payload]))
      .to.deep.equal([[1, [['jform[title]', 'Edited']]], [2, values]]);

    // The newer revision is stored first, so the earlier one is refused, which the form ignores.
    answer(requests[1], 0);
    expect(await newer).to.equal(true);
    answer(requests[0], 2);
    expect(await edit).to.equal(false);
    expect([runtime.state, runtime.acknowledged, runtime.failed]).to.deep.equal(['preserved', values, null]);
  });
});
