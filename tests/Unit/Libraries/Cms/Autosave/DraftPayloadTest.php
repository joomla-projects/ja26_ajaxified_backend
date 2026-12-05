<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  Autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave;

use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Autosave\DraftPayload;
use Joomla\CMS\Form\Form;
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
}
