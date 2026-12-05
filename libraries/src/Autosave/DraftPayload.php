<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Autosave;

use Joomla\CMS\Form\Field\FileField;
use Joomla\CMS\Form\Field\PasswordField;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The values of a whole edit form, stored as the name and value pairs the browser submits.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DraftPayload
{
    /**
     * Maximum length of a submitted field name.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    private const MAX_NAME_LENGTH = 1024;

    /**
     * Get the names of the form fields whose values are never stored in a draft.
     *
     * @param   Form  $form  The prepared edit form.
     *
     * @return  string[]
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function excludedNames(Form $form): array
    {
        $names   = [];
        $control = $form->getFormControl();

        // Read the fields as Form::getFieldset() does, without creating and setting up every field.
        foreach ($form->getXml()->xpath('//field[not(ancestor::field/form/*)]') ?: [] as $element) {
            $class = FormHelper::loadFieldClass((string) $element['type'] ?: 'text');

            if (!$class || (!is_a($class, PasswordField::class, true) && !is_a($class, FileField::class, true))) {
                continue;
            }

            // Build the control name as FormField::getName() does. Values of a multiple field are submitted below it.
            $segments   = array_map('strval', $element->xpath('ancestor::fields[@name]/@name') ?: []);
            $segments[] = (string) $element['name'];
            $name       = $control === '' ? array_shift($segments) : $control;

            foreach ($segments as $segment) {
                $name .= '[' . $segment . ']';
            }

            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    /**
     * Check the pairs sent by the browser and remove the values that are never stored.
     *
     * Only the jform values of the edit form are accepted. There can be no more pairs than PHP
     * accepts in one submitted form, because a restore submits them to the native reload task.
     *
     * @param   mixed     $payload   The pairs sent by the browser.
     * @param   string[]  $excluded  The names of fields whose values are never stored.
     *
     * @return  array  A list of [name, value] pairs.
     *
     * @throws  AutosaveException
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function normalize(mixed $payload, array $excluded): array
    {
        $limit = (int) \ini_get('max_input_vars') ?: 1000;

        if (!\is_array($payload) || !array_is_list($payload) || \count($payload) > $limit) {
            throw new AutosaveException('invalid_payload', 'The draft values are invalid.');
        }

        $pairs = [];

        foreach ($payload as $pair) {
            if (
                !\is_array($pair) || !array_is_list($pair) || \count($pair) !== 2
                || !\is_string($pair[0]) || !\is_string($pair[1])
                || \strlen($pair[0]) > self::MAX_NAME_LENGTH
                || preg_match('/^jform(?:\[[^\[\]]*\])+$/D', $pair[0]) !== 1
            ) {
                throw new AutosaveException('invalid_payload', 'The draft values are invalid.');
            }

            foreach ($excluded as $name) {
                if ($pair[0] === $name || str_starts_with($pair[0], $name . '[')) {
                    continue 2;
                }
            }

            $pairs[] = $pair;
        }

        return $pairs;
    }
}
