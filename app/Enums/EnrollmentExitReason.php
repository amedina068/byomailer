<?php

namespace App\Enums;

/**
 * Why a contact left a visual automation at a goal or an exit condition. An
 * enrollment that ended in another way (the end of the workflow, an
 * unsubscribe, an exit step or a failed email) has no exit reason.
 */
enum EnrollmentExitReason: string
{
    case Goal = 'goal';
    case ExitCondition = 'exit_condition';
}
