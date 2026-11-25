<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  com_users
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Component\Users\Administrator\Autosave;

use Joomla\CMS\Helper\UserGroupsHelper;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\User\User;
use Joomla\Component\Users\Administrator\Autosave\LevelAutosaveProvider;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\NativeReadFixture;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Test class for the view level draft provider.
 *
 * @since   __DEPLOY_VERSION__
 */
class LevelAutosaveProviderTest extends UnitTestCase
{
    use NativeReadFixture;

    /**
     * Sets up the fixture.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installNativeReadFixture();
        UserGroupsHelper::getInstance()->loadAll();
    }

    /**
     * Tears down the fixture.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function tearDown(): void
    {
        $this->restoreNativeReadFixture();
        parent::tearDown();
    }

    /**
     * A Super User group is detected at every position of the view level groups.
     *
     * @param   array    $rules          The group IDs of the view level.
     * @param   boolean  $administrator  Whether the user is a Super User.
     * @param   boolean  $allowed        The expected result.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('levels')]
    public function testProtectedGroupsAreCheckedAtEveryPosition(array $rules, bool $administrator, bool $allowed): void
    {
        $user = $this->createMock(User::class);
        $user->method('authorise')->willReturn($administrator);
        $provider = new LevelAutosaveProvider($this->createMock(MVCFactoryInterface::class));

        $this->assertSame($allowed, (new \ReflectionMethod($provider, 'canEditRules'))->invoke($provider, $user, $rules));
    }

    /**
     * Provides view level groups, Super User status and the expected result.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function levels(): array
    {
        return [[[1], false, true], [[42, 1], false, false], [[1, 42], false, false], [[1, 42], true, true], [[], false, true]];
    }
}
