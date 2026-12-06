<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  Autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Autosave\DraftPayload;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Test class for DraftPayload.
 *
 * @since   __DEPLOY_VERSION__
 */
class DraftPayloadTest extends UnitTestCase
{
    /**
     * The application before the test.
     *
     * @var    ?CMSApplicationInterface
     * @since  __DEPLOY_VERSION__
     */
    private ?CMSApplicationInterface $previousApplication;

    /**
     * Fields get the current user from the application, also the fields of subforms.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousApplication = Factory::$application;
        Factory::$application      = $this->createConfiguredStub(CMSApplicationInterface::class, ['getIdentity' => $this->createStub(User::class)]);
    }

    /**
     * Restore the application.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        Factory::$application = $this->previousApplication;

        parent::tearDown();
    }

    /**
     * Pairs keep their order and repeated names, as a submitted form does.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testValidPairsAreKeptInOrder(): void
    {
        $pairs = [
            ['jform[title]', 'Title'],
            ['jform[tags][]', '2'],
            ['jform[tags][]', '7'],
            ['jform[params][show_title]', ''],
        ];

        $this->assertSame($pairs, DraftPayload::normalize($pairs, []));
    }

    /**
     * Payloads that are not jform name and value pairs are rejected.
     *
     * @param   mixed  $payload  The payload sent by the browser.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadsAreRejected(mixed $payload): void
    {
        $this->expectException(AutosaveException::class);

        DraftPayload::normalize($payload, []);
    }

    /**
     * Provides payloads that must be rejected.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function invalidPayloads(): array
    {
        return [
            'not a list'          => [['jform[title]' => 'Title']],
            'not a pair'          => [[['jform[title]']]],
            'three elements'      => [[['jform[title]', 'Title', 'extra']]],
            'value not a string'  => [[['jform[title]', 1]]],
            'name not a string'   => [[[1, 'Title']]],
            'outside jform'       => [[['task', 'article.save']]],
            'token'               => [[['0123456789abcdef0123456789abcdef', '1']]],
            'jform without field' => [[['jform', 'Title']]],
            'unclosed bracket'    => [[['jform[title', 'Title']]],
            'other prefix'        => [[['jformx[title]', 'Title']]],
            'nested bracket'      => [[['jform[a[b]]', 'Title']]],
            'not an array'        => ['jform[title]=Title'],
        ];
    }

    /**
     * Excluded fields are removed, including values submitted below their name.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testExcludedFieldsAreRemoved(): void
    {
        $pairs = [
            ['jform[params][secret]', 'a'],
            ['jform[params][secret][0]', 'b'],
            ['jform[params][secret2]', 'c'],
            ['jform[title]', 'd'],
        ];

        $this->assertSame(
            [['jform[params][secret2]', 'c'], ['jform[title]', 'd']],
            DraftPayload::normalize($pairs, ['jform[params][secret]'])
        );
    }

    /**
     * A draft cannot hold more pairs than PHP accepts in one submitted form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPairsAboveTheSubmittedFormLimitAreRejected(): void
    {
        $limit = (int) \ini_get('max_input_vars') ?: 1000;

        $this->assertCount($limit, DraftPayload::normalize(array_fill(0, $limit, ['jform[tags][]', '1']), []));

        $this->expectException(AutosaveException::class);

        DraftPayload::normalize(array_fill(0, $limit + 1, ['jform[tags][]', '1']), []);
    }

    /**
     * Password and file fields of the prepared form are never stored.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPasswordAndFileFieldsAreExcluded(): void
    {
        $form = new Form('com_example.example', ['control' => 'jform']);
        $form->load(
            '<form>'
            . '<field name="title" type="text"/>'
            . '<field name="upload" type="file"/>'
            . '<field name="uploads" type="file" multiple="true"/>'
            . '<fields name="params"><field name="secret" type="password"/><field name="label" type="text"/></fields>'
            . '</form>'
        );

        $names = DraftPayload::excludedNames($form);
        sort($names);

        $this->assertSame(['jform[params][secret]', 'jform[upload]', 'jform[uploads]'], $names);
    }

    /**
     * Passwords in inline, external and nested subforms are never stored, in every row; their other values are.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testPasswordsInSubformsAreExcluded(): void
    {
        $form = $this->form(
            '<form><fields name="params">'
            . '<field name="accounts" type="subform" multiple="true"><form>'
            . '<field name="pass" type="password"/><field name="host" type="text"/>'
            . '<field name="keys" type="subform" multiple="true"><form><field name="key" type="password"/><field name="note" type="text"/></form></field>'
            . '</form></field>'
            . '<field name="single" type="subform"><form><field name="pass" type="password"/><field name="host" type="text"/></form></field>'
            . '<field name="external" type="subform" multiple="true" formsource="components/com_users/forms/login.xml"/>'
            . '</fields></form>'
        );

        $names = DraftPayload::excludedNames($form);
        sort($names);

        $this->assertSame(
            [
                'jform[params][accounts][][keys][][key]',
                'jform[params][accounts][][pass]',
                'jform[params][external][][password]',
                'jform[params][single][pass]',
            ],
            $names
        );

        $kept = [
            ['jform[params][accounts][accounts0][host]', 'smtp.example.org'],
            ['jform[params][accounts][accounts3][keys][keys1][note]', 'Backup'],
            ['jform[params][single][host]', 'imap.example.org'],
            ['jform[params][external][external0][username]', 'Primary'],
            ['jform[params][accountsx][accounts0][pass]', 'Other field'],
        ];
        $pairs = [
            ['jform[params][accounts][accounts0][pass]', 'dummy-1'],
            $kept[0],
            ['jform[params][accounts][accounts3][pass]', 'dummy-2'],
            ['jform[params][accounts][accounts3][keys][keys1][key]', 'dummy-3'],
            $kept[1],
            ['jform[params][single][pass]', 'dummy-4'],
            $kept[2],
            ['jform[params][external][external0][password]', 'dummy-5'],
            $kept[3],
            $kept[4],
        ];

        $this->assertSame($kept, DraftPayload::normalize($pairs, $names));
    }

    /**
     * A subform that cannot be read is excluded as a whole, as its passwords cannot be known.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUnreadableSubformsAreExcluded(): void
    {
        $form = $this->form(
            '<form><fields name="params">'
            . '<field name="missing" type="subform" multiple="true" formsource="components/com_example/forms/missing.xml"/>'
            . '<field name="label" type="text"/>'
            . '</fields></form>'
        );

        $this->assertSame(['jform[params][missing]'], DraftPayload::excludedNames($form));
    }

    /**
     * Create a form whose fields can be set up.
     *
     * @param   string  $xml  The form definition.
     *
     * @return  Form
     *
     * @since   __DEPLOY_VERSION__
     */
    private function form(string $xml): Form
    {
        // Form::getInstance() keeps subforms by name, so each form of a test has its own name.
        $form = new Form('com_example.' . $this->name(), ['control' => 'jform']);
        $form->setDatabase($this->createStub(DatabaseInterface::class));
        $form->load($xml);

        return $form;
    }
}
