/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

describe('Native Article draft protection', () => {
  let draftIds;
  const rememberInstance = () => cy.window().then((win) => {
    const binding = win.Joomla.getOptions('plg_system_autosave');
    expect(binding.available).to.equal(true);
    expect(binding.draftId).to.match(/^[a-f0-9]{32}$/);
    draftIds.push(binding.draftId);
  });

  beforeEach(() => {
    draftIds = [];
    cy.doAdministratorLogin();
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      const task = new URL(request.url).searchParams.get('task');
      if (task === 'draft.preserve') request.alias = 'preserveDraft';
      if (task === 'draft.detect') request.alias = 'detectDraft';
    });
  });

  afterEach(() => {
    draftIds.forEach((id) => cy.task('queryDB', `DELETE FROM #__autosave_drafts WHERE draft_id = '${id}'`));
    cy.task('queryDB', "DELETE FROM #__content WHERE title IN ('Autosave fixture', 'Recovered autosave title', 'Recovered autosave title, continued')");
  });

  it('starts detection and presents compact readiness without exposed retention paragraphs', () => {
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.detect') {
        request.alias = 'detectDraft';
        request.continue((reply) => reply.setDelay(500));
      }
    });
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
    cy.wait('@detectDraft').its('response.body.success').should('equal', true);
    // An unchanged form shows no status; the status is at the end of the sticky page toolbar.
    cy.get('#subhead-container #plg-system-autosave-status [data-draft-state="clean"]').should(($state) => {
      expect($state).not.to.have.attr('hidden');
      expect($state.text().trim()).to.equal('');
    });
    cy.get('[data-draft-status]').should('have.attr', 'aria-busy', 'false');
    cy.get('[data-draft-status]').should('not.have.attr', 'aria-live');
    cy.get('#plg-system-autosave').should('exist');
    cy.get('[data-draft-details]').should('not.exist');
    cy.get('[data-draft-status]').should('have.attr', 'title').and('contain', 'Use Save or Apply');
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.preserve') {
        request.alias = 'preserveDraft';
        request.continue((reply) => reply.setDelay(500));
      }
    });
    // The plugin places its controls directly before the unchanged native form.
    cy.get('#plg-system-autosave').next().should('match', 'form[name="adminForm"]');
    cy.get('form[name="adminForm"] [data-draft-ui]').should('not.exist');
    cy.get('#jform_alias').type('autosave-status-fixture');
    cy.get('[data-draft-state="preserving"]').should('be.visible').and('contain.text', 'Autosaving...');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="preserved"]').should('be.visible').and('contain.text', 'Autosaved')
      .find('.icon-check').should('exist');
    // A routine autosave is not reported.
    cy.get('#system-message-container joomla-alert[type="warning"]').should('not.exist');
  });

  it('reports a server that cannot be reached once, and recovers without the user', () => {
    let detections = 0;
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      if (new URL(request.url).searchParams.get('task') === 'draft.detect') {
        request.alias = 'detectDraft';
        detections += 1;
        if (detections <= 2) request.reply({ statusCode: 503, body: { success: false, data: { code: 'service_unavailable' } } });
      }
    });
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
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

  it('starts every opened New Article form fresh, without offering earlier unsaved articles', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
    cy.wait('@detectDraft');
    cy.get('[data-draft-alert]').should('not.exist');
    cy.get('#jform_alias').clear().type('autosave-independent-creation');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.clickToolbarButton('Cancel');
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
    cy.get('#jform_alias').should('have.value', '');
    cy.get('[data-draft-alert]').should('not.exist');
    // A form that is only shown stores no draft.
    cy.window().then((win) => {
      cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id = '${win.Joomla.getOptions('plg_system_autosave').draftId}'`)
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
    });
  });

  it('offers the same unfinished creation automatically after repeated reloads', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
    cy.wait('@detectDraft');
    cy.get('#jform_alias').clear().type('autosave-reload-creation');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.reload();
    rememberInstance();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('#system-message-container [data-draft-alert]').should('be.visible');
    cy.get('[data-draft-action="show-recovery"]').should('not.exist');
    cy.reload();
    rememberInstance();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('#system-message-container [data-draft-alert]').should('be.visible');
    cy.get('[data-draft-alert] [data-draft-action="review"]').click();
    cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
    cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'autosave-reload-creation');
    cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    cy.get('#jform_alias').should('have.value', 'autosave-reload-creation');
  });

  it('protects an incomplete creation without creating a saved item Article', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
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

  it('restores the whole draft into a fresh native form', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberInstance();
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.reload();
      rememberInstance();
      cy.get('#jform_access').select('Special');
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
      cy.clickDialogConfirm(true);
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      // The draft is the whole form, so its access replaces the access chosen after reopening.
      cy.get('#jform_access option:selected').should('have.text', 'Public');
      // A reload shows the restored values again, as the native form keeps them in the session. The work done
      // since is offered, newest first, and those older values are not autosaved as newer work.
      // The page waits are not counted: earlier pages of this test sent requests that it did not wait for.
      cy.get('#jform_title').clear().type('Recovered autosave title, continued');
      cy.get('[data-draft-state="preserved"]', { timeout: 10000 }).should('be.visible');
      cy.reload();
      rememberInstance();
      cy.get('[data-draft-alert] [data-draft-action="review"]').should('be.visible');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.clickDialogConfirm(true);
      cy.get('#jform_title').should('have.value', 'Recovered autosave title, continued');
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Article saved.');
      cy.task('queryDB', `SELECT title FROM #__content WHERE id = ${article.id}`)
        .then((rows) => expect(rows[0].title).to.equal('Recovered autosave title, continued'));
      // The saved article is the source of truth, so none of its drafts is offered any more.
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE target_id = '${article.id}' AND saved = 0`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberInstance();
      cy.wait('@detectDraft');
      cy.get('[data-draft-alert]').should('not.exist');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title, continued');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('retires the working draft on Apply and offers only later unsaved work on reopening', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberInstance();
      cy.wait('@detectDraft');
      cy.get('[data-draft-action="show-recovery"]').should('not.exist');
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      cy.checkForSystemMessage('Article saved.');
      rememberInstance();
      cy.wait('@detectDraft');
      cy.get('[data-draft-alert]').should('not.exist');
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.then(() => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
        .then((rows) => expect(rows[0].payload).to.equal(null));
      cy.get('#jform_title').clear().type('Autosave fixture');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Cancel');
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      rememberInstance();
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
    it(`retires TinyMCE drafts through native Apply and Save & Close for ${creating ? 'new' : 'existing'} Articles`, () => {
      const open = creating
        ? cy.visit('/administrator/index.php?option=com_content&task=article.add')
        : cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
            cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
          });
      open.then(() => {
        rememberInstance();
        cy.wait('@detectDraft');
        cy.get('#jform_title').clear().type('Autosave fixture');
        cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('not.be.empty')
          .then((body) => cy.wrap(body).clear().type('Canonical body saved through TinyMCE'));
        // Editor content sends no event to the form; the script notices it on its next timed check.
        cy.get('[data-draft-state="preserved"]', { timeout: 15000 }).should('be.visible');
        cy.clickToolbarButton('Save');
        cy.checkForSystemMessage('Article saved.');
        rememberInstance();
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
        rememberInstance();
        cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
        cy.get('[data-draft-alert]').should('not.exist');
        cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
        cy.get('#jform_articletext_ifr').its('0.contentDocument.body')
          .should('contain.text', 'Later canonical body saved through TinyMCE');
      });
    });
  });

  it('continues the draft of a new article whose save failed, so the saved article leaves no draft', () => {
    cy.db_createArticle({ title: 'Autosave fixture', alias: 'autosave-taken-alias' }).then(() => {
      cy.visit('/administrator/index.php?option=com_content&task=article.add');
      rememberInstance();
      cy.wait('@detectDraft');
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.get('#jform_alias').clear().type('autosave-taken-alias');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      // The save fails, and Joomla shows the form again with its values.
      cy.get('#system-message-container').should('contain.text', 'alias');
      rememberInstance();
      cy.get('#jform_alias').clear().type('autosave-free-alias');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.clickToolbarButton('Save');
      cy.checkForSystemMessage('Article saved.');
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id IN ('${draftIds.join("','")}') AND saved = 0`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
      cy.visit('/administrator/index.php?option=com_content&task=article.add');
      rememberInstance();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
      cy.get('[data-draft-alert]').should('not.exist');
    });
  });

  it('keeps ordinary native saving available when draft preservation fails', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberInstance();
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
});
