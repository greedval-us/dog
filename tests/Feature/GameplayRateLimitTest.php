<?php

use App\Models\User;

test('shop attempts are limited per player without consuming other gameplay or account limits', function () {
    $player = User::factory()->create();
    $this->actingAs($player);

    foreach (range(1, 15) as $attempt) {
        $this->postJson(route('shop.store'))->assertUnprocessable();
    }

    $this->postJson(route('shop.store'))->assertTooManyRequests();
    $this->postJson(route('pet-slots.store'))->assertUnprocessable();
    $this->putJson(route('user-password.update'))->assertUnprocessable();
    $this->actingAs(User::factory()->create())->postJson(route('shop.store'))->assertUnprocessable();

    $this->actingAs($player);
    $this->travel(61)->seconds();
    $this->postJson(route('shop.store'))->assertUnprocessable();
});
