<?php
/**
 * File containing the expAiLayoutsRefusedException class.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expai
 */

/**
 * A layout proposal that still failed the checks of the layout spec service after the repairs
 * (expAiLayoutsGenerator::generate()): the errors go to the panel with the message.
 */
class expAiLayoutsRefusedException extends expAiException
{
    /** @var array list of { code, path, message } */
    public $errors = array();
}
