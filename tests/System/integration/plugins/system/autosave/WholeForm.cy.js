/**
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

describe('Autosave of the whole edit form', () => {
  let draftIds;

  const remember = () => cy.window().then((win) => {
    const binding = win.Joomla.getOptions('plg_system_autosave');
    expect(binding.available).to.equal(true);
    draftIds.push(binding.draftId);
  });

  beforeEach(() => {
    draftIds = [];
    cy.doAdministratorLogin();
    cy.intercept('POST', '**/administrator/index.php*', (request) => {
      const task = new URL(request.url).searchParams.get('task');
      if (task === 'draft.detect') request.alias = 'detectDraft';
      if (task === 'draft.preserve') request.alias = 'preserveDraft';
      if (task === 'draft.discard') request.alias = 'discardDraft';
    });
  });

  afterEach(() => {
    draftIds.forEach((id) => cy.task('queryDB', `DELETE FROM #__autosave_drafts WHERE draft_id = '${id}'`));
    cy.task('queryDB', "DELETE FROM #__content WHERE title = 'Whole form fixture'");
  });

  it('restores fields outside the old field list and editor content changed without a DOM event', () => {
    cy.db_createArticle({ title: 'Whole form fixture', introtext: '<p>Saved body</p>' }).then((article) => {
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      remember();
      cy.wait('@detectDraft');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');

      // setValue() fires no DOM event; the editor content is read through the editor API when the form is captured.
      // TinyMCE ignores content that is set before it has loaded the content of its field.
      cy.get('#jform_articletext_ifr').its('0.contentDocument.body').should('contain.text', 'Saved body');
      cy.window().then((win) => {
        win.Joomla.editors.instances.jform_articletext.setValue('<p>Unsaved editor body</p>');
      });

      // The meta description was not part of the old Article field list.
      // The field is on the Publishing tab, which is not shown.
      cy.get('#jform_metadesc').clear({ force: true }).type('Unsaved meta description', { force: true });
      cy.wait('@preserveDraft', { timeout: 40000 }).its('response.body.success').should('equal', true);
      cy.get('[data-draft-state="preserved"]').should('be.visible');

      cy.reload();
      remember();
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
      remember();
    });
  });

  it('does not report an untouched article as unsaved work', () => {
    cy.db_createArticle({ title: 'Whole form fixture', introtext: '<p>Saved body</p>' }).then((article) => {
      // Only the timed snapshot is controlled; editors still start with their own timers.
      cy.clock(Date.now(), ['setInterval']);
      cy.visit(`/administrator/index.php?option=com_content&task=article.edit&id=${article.id}`);
      remember();
      cy.wait('@detectDraft');
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
      // Five timed snapshots: a detected change would mark the form dirty at once.
      cy.tick(10000);
      cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    });
  });

  it('removes the draft when the edits are undone, so only changed values are kept', () => {
    cy.visit('/administrator/index.php?option=com_content&task=article.add');
    remember();
    cy.wait('@detectDraft');
    cy.get('#jform_title').type('Temporary title');
    cy.wait('@preserveDraft').its('response.body.success').should('equal', true);
    // The form waits for a pause in typing before the stored draft is removed.
    cy.get('#jform_title').clear();
    cy.wait('@discardDraft').its('response.body.success').should('equal', true);
    cy.get('[data-draft-state="clean"]').should('not.have.attr', 'hidden');
    cy.then(() => cy.task('queryDB', `SELECT COUNT(*) AS total FROM #__autosave_drafts WHERE draft_id = '${draftIds[draftIds.length - 1]}'`))
      .then((rows) => expect(Number(rows[0].total)).to.equal(0));
  });
});
