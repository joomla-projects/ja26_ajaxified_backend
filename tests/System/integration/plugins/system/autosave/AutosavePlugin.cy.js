/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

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

  it('can autosave a changed form and show it in the toolbar', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.success').should('equal', true);
    // An unchanged form shows no status; the status is at the end of the sticky page toolbar.
    cy.get('#subhead-container #plg-system-autosave-status [data-draft-state="clean"]').should('not.have.attr', 'hidden');
    cy.get('#jform_alias').type('autosave-status-fixture');
    cy.wait('@preserveDraft').then(({ request, response }) => {
      expect(response.body.success).to.equal(true);
      // The draft keeps the whole form, as the name and value pairs the browser submits.
      const values = Object.fromEntries(request.body.payload);
      expect(values['jform[title]']).to.equal('');
      expect(values['jform[alias]']).to.equal('autosave-status-fixture');
      expect(values).to.have.property('jform[access]');
    });
    cy.get('[data-draft-state="preserved"]').should('be.visible').and('contain.text', 'Autosaved');
    // A routine autosave is not reported, and it saves nothing but the draft.
    cy.get('#system-message-container joomla-alert[type="warning"]').should('not.exist');
    cy.task('queryDB', "SELECT COUNT(*) AS total FROM #__content WHERE alias = 'autosave-status-fixture'")
      .then((rows) => expect(Number(rows[0].total)).to.equal(0));
  });

  it('offers every unsaved draft of a new article that the browser tab kept', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft');
    // The tab starts without drafts of earlier tests.
    cy.window().then((win) => win.sessionStorage.removeItem('plg_system_autosave.creation'));
    cy.get('#jform_alias').type('autosave-kept-first');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // The reloaded tab offers that draft. The user works on in the empty form instead of restoring it.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 1);
    cy.get('#jform_metadesc').clear({ force: true }).type('Kept second', { force: true });
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // Each page kept its own work, so both drafts are offered, newest first.
    cy.reload();
    rememberDraft();
    cy.wait('@detectDraft').then(({ request, response }) => {
      expect(request.body.kept_ids).to.deep.equal([draftIds[0], draftIds[1]]);
      expect(response.body.data.candidates.map((candidate) => candidate.draft_id)).to.deep.equal([draftIds[1], draftIds[0]]);
    });
    cy.get('[data-draft-alert] [data-draft-alert-message="several"]').should('be.visible');
    // A new form opened again starts fresh.
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    rememberDraft();
    cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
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
      cy.visit(edit);
      rememberDraft();
      cy.wait('@detectDraft').its('response.body.data.candidates').should('have.length', 0);
      cy.get('[data-draft-alert]').should('not.exist');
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
