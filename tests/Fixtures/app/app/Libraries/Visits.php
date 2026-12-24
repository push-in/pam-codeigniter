<?php

namespace App\Libraries;

/**
 * Counts the requests one worker has served: a worker keeps the application,
 * and its statics, between requests.
 */
final class Visits
{
    public static int $count = 0;
}
