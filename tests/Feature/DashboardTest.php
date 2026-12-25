<?php

use function Pest\Laravel\get;

test('the dashboard of the queue is closed, unless it is turned on', function (bool $on, int $status): void {
    config(['horizon.dashboard' => $on]);

    get('/horizon')->assertStatus($status);
    get('/horizon/api/stats')->assertStatus($status);
})->with([[false, 403], [true, 200]]);
