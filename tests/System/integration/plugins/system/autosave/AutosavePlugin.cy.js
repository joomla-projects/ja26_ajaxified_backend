/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

describe('Test that the autosave system plugin', () => {
  let draftIds;
  // A page autosaves its last changes when it is left, which can be after its test ended. Those requests are
  // not waited for by the next test, and the drafts of the earlier tests are deleted again after each test.
  const allDraftIds = [];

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
  // written it.
  const storedDraft = (id, attempts = 50) => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${id}'`)
    .then((rows) => {
      if (rows.length || attempts === 1) return rows;
      // eslint-disable-next-line cypress/no-unnecessary-waiting -- Cypress does not retry a database query.
      return cy.wait(200, { log: false }).then(() => storedDraft(id, attempts - 1));
    });

  beforeEach(() => {
    draftIds = [];
    cy.doAdministratorLogin();
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      const draftId = request.body?.draft_id;
      if (allDraftIds.includes(draftId) && !draftIds.includes(draftId)) return;
      const task = new URL(request.url).searchParams.get('task');
      if (task === 'draft.detect') request.alias = 'detectDraft';
      if (task === 'draft.preserve') request.alias = 'preserveDraft';
      if (task === 'draft.discard') request.alias = 'discardDraft';
    });
  });

  afterEach(() => {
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
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Article saved.');
      cy.task('queryDB', `SELECT title FROM #__content WHERE id = ${article.id}`)
        .then((rows) => expect(rows[0].title).to.equal('Recovered autosave title, continued'));
      // The saved article is the source of truth, so none of its drafts is offered any more.
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE target_id = '${article.id}' AND saved = 0`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('[data-draft-alert]').should('not.exist');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title, continued');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('clears the drafts of an article on Apply', () => {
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
    it(`clears the drafts when ${creating ? 'a new' : 'an existing'} article edited in the editor is saved`, () => {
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
    cy.wait('@discardDraft');
    cy.wait('@detectDraft');
    rememberDraft();
    cy.get('#jform_type').should('have.value', 'list');
    cy.get('#jform_title').should('have.value', 'Autosave fixture');
    cy.get('[data-draft-state="preserved"]').should('be.visible');
    cy.get('[data-draft-alert]').should('not.exist');
    cy.then(() => cy.task('queryDB', `SELECT draft_id, payload FROM #__autosave_drafts WHERE draft_id IN ('${draftIds[0]}', '${draftIds[1]}')`))
      .then((rows) => {
        expect(rows).to.have.length(1);
        expect(rows[0].draft_id).to.equal(draftIds[1]);
        const values = Object.fromEntries(JSON.parse(rows[0].payload));
        expect(values['jform[title]']).to.equal('Autosave fixture');
        expect(values['jform[type]']).to.equal('list');
      });
    // A reload offers the values of the new type, not the older values of the form before the change.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates')
      .then((candidates) => expect(candidates.map((candidate) => candidate.draft_id)).to.deep.equal([draftIds[1]]));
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
      // TinyMCE ignores content that is set before it has loaded the content of its field. The user works in the
      // editor, which makes it the active editor.
      cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('contain.text', 'Saved body')
        .then((body) => cy.wrap(body).click());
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
    cy.wait('@discardDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
      .then((rows) => expect(Number(rows[0].total)).to.equal(0));
  });
});
