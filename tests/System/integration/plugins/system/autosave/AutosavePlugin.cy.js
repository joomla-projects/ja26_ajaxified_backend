/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

describe('Test that the autosave system plugin', () => {
  let draftIds;
  // A page autosaves its last changes when it is left, which can be after its test ended. Those requests are
  // not waited for by the next test, and the drafts of the earlier tests are deleted again after each test.
  const allDraftIds = [];
  // Queries that put back what a test changed, e.g. extension settings, or that delete what it created.
  let restoreQueries;

  // Each page of an edit form has its own draft, which the tests delete.
  const rememberDraft = () => cy.window().then((win) => {
    const configuration = win.Joomla.getOptions('plg_system_autosave');
    expect(configuration.available).to.equal(true);
    expect(configuration.draftId).to.match(/^[a-f0-9]{32}$/);
    draftIds.push(configuration.draftId);
    allDraftIds.push(configuration.draftId);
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
    });
  });

  afterEach(() => {
    restoreQueries.forEach((query) => cy.task('queryDB', query));
    cy.task('queryDB', `DELETE FROM #__autosave_drafts WHERE draft_id IN ('${allDraftIds.join("','")}')`);
    cy.task('queryDB', "DELETE FROM #__content WHERE title IN ('Autosave fixture', 'Recovered autosave title')");
  });

  it('offers the unsaved drafts of new articles in a new form', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_metadesc').clear({ force: true }).type('Unsaved new article', { force: true });
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // A new form opened from a fresh browser tab, e.g. after the browser stopped, offers that work first.
    cy.window().then((win) => win.sessionStorage.clear());
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates.0.draft_id').then((id) => expect(id).to.equal(draftIds[0]));
    // The newest draft is selected, and restored into the new form.
    cy.get('[data-draft-alert] [data-draft-action="review"]').click();
    cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
    cy.get('#jform_metadesc').should('have.value', 'Unsaved new article');
    rememberDraft();
  });

  it('does not offer a draft whose form was closed', () => {
    const add = '/administrator/index.php?option=com_content&task=article.add';
    const offered = () => cy.wait('@detectDraft').its('response.body.data.candidates')
      .then((candidates) => candidates.map((candidate) => candidate.draft_id));
    cy.visit(add);
    rememberDraft();
    cy.wait('@detectDraft');
    cy.get('#jform_metadesc').clear({ force: true }).type('Unsaved new article', { force: true });
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // A close that a script cancels keeps the form open, so leaving the page later keeps the draft. A new form
    // opened from a fresh browser tab offers it.
    cy.get('form[name="adminForm"]').then(([form]) => form.addEventListener('submit', (event) => event.preventDefault(), { once: true }));
    cy.clickToolbarButton('Cancel');
    cy.get('#jform_metadesc').should('have.value', 'Unsaved new article');
    cy.window().then((win) => win.sessionStorage.clear());
    cy.visit(add);
    rememberDraft();
    offered().then((ids) => expect(ids).to.include(draftIds[0]));
    cy.get('#jform_metadesc').clear({ force: true }).type('Closed new article', { force: true });
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // Close throws the work away: the draft gets a revision without values, so it is offered no more. The page sends
    // it while it is left, which Cypress does not see in every browser, so the draft is read until it changes.
    const cleared = (until) => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[1]}'`)
      .then((rows) => {
        if (rows.length === 1 && rows[0].payload === null) return;
        expect(Date.now(), 'the draft is cleared within 10 seconds').to.be.below(until);
        cleared(until);
      });
    cy.clickToolbarButton('Cancel');
    cy.then(() => cleared(Date.now() + 10000));
    cy.window().then((win) => win.sessionStorage.clear());
    cy.visit(add);
    rememberDraft();
    offered().then((ids) => expect(ids).not.to.include(draftIds[1]));
  });

  it('can restore a draft of the whole form, and Save closes it', () => {
    cy.db_createArticle({ title: 'Autosave fixture', introtext: '<p>Saved body</p>' }).then((article) => {
      const edit = `/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`;
      // The article is created without a version. A new installation keeps versions of articles.
      const versions = () => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__history WHERE item_id = 'com_content.article.${article.id}'`)
        .then((rows) => Number(rows[0].total));
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      // The meta description is on the Publishing tab, which is not shown.
      cy.get('#jform_metadesc').clear({ force: true }).type('Unsaved meta description', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      // Typing in the editor sends no event to the form; autosave reads the editor content through the editor API
      // on its next timed check. TinyMCE shows the content of its field once it has loaded.
      cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('contain.text', 'Saved body')
        .then((body) => cy.wrap(body).clear().type('Unsaved editor body'));
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.get('[data-draft-state="preserved"]').should('be.visible');
      cy.reload();
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      // The unsaved changes are offered in the system message area, above the unchanged form.
      cy.get('#system-message-container [data-draft-alert]').should('be.visible');
      cy.get('#jform_metadesc').should('have.value', '');
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="compare"]').click();
      cy.get('joomla-dialog [data-draft-detail] table').should('contain.text', 'Unsaved meta description');
      cy.get('joomla-dialog [data-draft-detail-toolbar] [data-draft-action="restore"]').should('be.visible').click();
      // The reload task of the form shows the draft; nothing is saved until Save.
      cy.get('#jform_metadesc').should('have.value', 'Unsaved meta description');
      cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('contain.text', 'Unsaved editor body');
      cy.task('queryDB', `SELECT metadesc FROM #__content WHERE id = ${article.id}`).its('0.metadesc').should('equal', '');
      rememberDraft();
      // The restored form continues the work in its own draft and removes the restored draft, then detects the drafts.
      cy.wait('@discardDraft');
      cy.wait('@detectDraft');
      // The restored draft keeps no values, so it is offered no more. Its form, e.g. in a tab that is still open, can
      // go on autosaving in it.
      cy.then(() => cy.task('queryDB', `SELECT saved, payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`))
        .then((rows) => expect(rows.map((row) => [Number(row.saved), row.payload])).to.deep.equal([[0, null]]));
      // Autosave and restore never saved the article, so they created no version. Save creates one, as usual.
      versions().should('equal', 0);
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Article saved.');
      versions().should('equal', 1);
      cy.task('queryDB', `SELECT metadesc FROM #__content WHERE id = ${article.id}`).its('0.metadesc').should('equal', 'Unsaved meta description');
      // Save closes the draft of the saved form, so the article is opened again without an offer. The reloaded page
      // that only showed the form has a draft without values.
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE target_id = '${article.id}' AND saved = 0 AND payload IS NOT NULL`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(0));
      // A late autosave of the saved form, e.g. sent as its page was left, cannot store the closed draft again.
      cy.window().then((win) => win.fetch('index.php?option=com_ajax&plugin=autosave&group=system&format=json&task=draft.preserve', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': win.Joomla.getOptions('csrf.token') },
        body: JSON.stringify({ draft_id: draftIds[2], client_revision: 99, payload: [['jform[metadesc]', 'Late autosave']] }),
      }).then((response) => response.json())).its('success').should('equal', false);
      cy.then(() => cy.task('queryDB', `SELECT saved, payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[2]}'`))
        .then((rows) => expect(rows.map((row) => [Number(row.saved), row.payload])).to.deep.equal([[1, null]]));
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
      cy.get('[data-draft-alert]').should('not.exist');
    });
  });

  it('keeps a restored new user note with its user', () => {
    cy.db_createUser({ name: 'Autosave note user', username: 'autosavenote', email: 'autosavenote@example.com' }).then((id) => {
      restoreQueries.push(`DELETE FROM #__users WHERE id = ${id}`, `DELETE FROM #__user_usergroup_map WHERE user_id = ${id}`);
      // A note is added from the row of its user, which the form shows as the user of the note.
      const add = `/administrator/index.php?option=com_users&task=note.add&u_id=${id}`;
      const candidates = () => cy.wait('@detectDraft').its('response.body.data.candidates')
        .then((list) => list.map((candidate) => candidate.draft_id));
      cy.visit(add);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_subject').clear().type('Unsaved note');
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.window().then((win) => win.sessionStorage.clear());
      cy.visit(add);
      rememberDraft();
      candidates().then((ids) => expect(ids).to.include(draftIds[0]));
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.get('#jform_subject').should('have.value', 'Unsaved note');
      rememberDraft();
      cy.wait('@discardDraft');
      cy.wait('@detectDraft');
      // The restored form keeps the note with its user, so a new note of that user offers it again.
      cy.window().then((win) => win.sessionStorage.clear());
      cy.visit(add);
      rememberDraft();
      candidates().then((ids) => expect(ids).to.include(draftIds[2]));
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

  it('keeps the draft of another tab that autosaved the same values', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      const edit = `/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`;
      // Two tabs autosave the same change.
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_metadesc').clear({ force: true }).type('Same meta description', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('#jform_metadesc').clear({ force: true }).type('Same meta description', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      // The first tab keeps its draft, so a tab that is still open goes on autosaving in it.
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id IN ('${draftIds[0]}', '${draftIds[1]}') AND payload IS NOT NULL`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(2));
      // The two drafts hold the same values, so they are offered once.
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      // A draft whose values differ only in whitespace holds other values, so it is offered on its own.
      cy.get('#jform_metadesc').clear({ force: true }).type('Same meta description ', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 2);
      // Discarding the drafts with the same values keeps it.
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-select]').uncheck({ force: true });
      cy.then(() => cy.get(`joomla-dialog [data-draft-select]:not([value="${draftIds[2]}"])`).check({ force: true }));
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="discard"]').click();
      cy.clickDialogConfirm(true);
      cy.wait('@discardDraft').its('response.body.success').should('equal', true);
      cy.then(() => cy.task('queryDB', `SELECT draft_id FROM #__autosave_drafts WHERE draft_id IN ('${draftIds[0]}', '${draftIds[1]}', '${draftIds[2]}') AND payload IS NOT NULL`))
        .then((rows) => expect(rows.map((row) => row.draft_id)).to.deep.equal([draftIds[2]]));
    });
  });

  it('keeps a restored draft that was autosaved again after it was read', () => {
    cy.db_createArticle({ title: 'Autosave fixture' }).then((article) => {
      const edit = `/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`;
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      cy.get('#jform_metadesc').clear({ force: true }).type('Meta description of another tab', { force: true });
      cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      // The other tab autosaves again right after this form read its draft, so the revision that was read is older.
      cy.intercept('POST', '**/administrator/index.php*', (request) => {
        if (new URL(request.url).searchParams.get('task') === 'draft.read') {
          request.continue((response) => {
            response.body.data.client_revision -= 1;
          });
        }
      });
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.get('#jform_metadesc').should('have.value', 'Meta description of another tab');
      rememberDraft();
      // The restored form keeps the values in its own draft, and leaves the newer revision of the other tab.
      cy.wait('@discardDraft').its('response.body.data.code').should('equal', 'draft_changed');
      cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}' AND payload IS NOT NULL`))
        .then((rows) => expect(Number(rows[0].total)).to.equal(1));
    });
  });

  it('never autosaves the menu assignment of a module, which a restore cannot show', () => {
    cy.db_createModule({ title: 'Autosave fixture', module: 'mod_custom' }).then((id) => {
      restoreQueries.push(`DELETE FROM #__modules WHERE id = ${id}`, `DELETE FROM #__modules_menu WHERE moduleid = ${id}`);
      const edit = `/administrator/index.php?option=com_modules&task=module.edit&id=${id}`;
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      // The edit layout shows the assignment as saved, so a draft never keeps it.
      cy.get('#jform_assignment').select('-', { force: true });
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').then(({ request }) => {
        const names = request.body.payload.map(([name]) => name);
        expect(names).to.include('jform[title]');
        expect(names.filter((name) => name.startsWith('jform[assign'))).to.deep.equal([]);
      });
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('#jform_assignment').should('have.value', '0');
      rememberDraft();
      // Save keeps the saved assignment.
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Module saved.');
      cy.task('queryDB', `SELECT title FROM #__modules WHERE id = ${id}`).its('0.title').should('equal', 'Recovered autosave title');
      cy.task('queryDB', `SELECT menuid FROM #__modules_menu WHERE moduleid = ${id}`)
        .then((rows) => expect(rows.map((row) => Number(row.menuid))).to.deep.equal([0]));
    });
  });

  it('keeps saving available when autosave fails', () => {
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

  it('autosaves only the changes that the user makes', () => {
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
      // An unchecked checkbox submits no value, so checking it only adds a value to the form.
      cy.get('#jform_images_image_intro_alt_empty').check({ force: true });
      cy.wait('@preserveDraft').then(({ request, response }) => {
        expect(response.body.success).to.equal(true);
        expect(Object.fromEntries(request.body.payload)).to.have.property('jform[images][image_intro_alt_empty]');
      });
    });
    cy.db_createModule({ title: 'Autosave fixture', module: 'mod_custom' }).then((id) => {
      restoreQueries.push(`DELETE FROM #__modules WHERE id = ${id}`, `DELETE FROM #__modules_menu WHERE moduleid = ${id}`);
      cy.visit(`/administrator/index.php?option=com_modules&task=module.edit&id=${id}`);
      rememberDraft();
      cy.wait('@detectDraft');
      // The ordering of a module is loaded from the server after the page loaded, which adds its field to the form.
      cy.get('joomla-field-module-order select option').should('exist');
      cy.tick(10000);
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('never autosaves the key of a request task, and keeps it on restore', () => {
    cy.db_createSchedulerTask({
      title: 'Autosave fixture',
      type: 'plg_task_requests_task_get',
      execution_rules: { 'rule-type': 'manual' },
      cron_rules: { type: 'manual', exp: '' },
      params: {
        url: 'https://example.com', timeout: 120, auth: 1, authType: 'Bearer', authKey: 'autosave-test-key',
      },
    }).then((task) => {
      restoreQueries.push(`DELETE FROM #__scheduler_tasks WHERE id = ${task.id}`);
      const edit = `/administrator/index.php?option=com_scheduler&task=task.edit&id=${task.id}`;
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft');
      // The key is a secret in a text field, so a draft never stores it.
      cy.get('#jform_title').clear().type('Recovered autosave title');
      cy.wait('@preserveDraft').then(({ request }) => {
        const names = request.body.payload.map(([name]) => name);
        expect(names).to.include('jform[title]');
        expect(names).not.to.include('jform[params][authKey]');
      });
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
      cy.get('[data-draft-alert] [data-draft-action="review"]').click();
      cy.get('joomla-dialog [data-draft-list-toolbar] [data-draft-action="restore"]').click();
      // A restore keeps the key that the form shows, so Save keeps it too.
      cy.get('#jform_title').should('have.value', 'Recovered autosave title');
      cy.get('#jform_params_authKey').should('have.value', 'autosave-test-key');
      rememberDraft();
      cy.clickToolbarButton('Save & Close');
      cy.checkForSystemMessage('Item saved');
      cy.task('queryDB', `SELECT title, params FROM #__scheduler_tasks WHERE id = ${task.id}`).then(([row]) => {
        expect(row.title).to.equal('Recovered autosave title');
        expect(JSON.parse(row.params).authKey).to.equal('autosave-test-key');
      });
    });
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
      cy.then(() => cy.task('queryDB', `SELECT payload FROM #__autosave_drafts WHERE draft_id = '${draftIds[0]}'`)).then((rows) => {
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
