<?php

use Database\Seeders\DogSeeder;
use Illuminate\Support\Facades\Vite;

test('a new player can skip a contextual step and resume it through the mobile journal', function () {
    $this->withVite();
    Vite::useHotFile(storage_path('framework/testing-vite.hot'));
    config(['inertia.ssr.enabled' => false]);
    $this->seed(DogSeeder::class);

    $page = visit(route('register', absolute: false), [
        'viewport' => ['width' => 390, 'height' => 844],
        'reducedMotion' => 'reduce',
    ]);
    $page->click('.language-switcher button[lang="en"]')
        ->fill('#name', 'Quest player')
        ->fill('#username', 'quest_player')
        ->fill('#email', 'quest-player@example.test')
        ->fill('#password', 'DogLive-Guide-42!')
        ->fill('#password_confirmation', 'DogLive-Guide-42!')
        ->click('[data-test="register-user-button"]')
        ->assertSeeIn('.quest-hint', 'Visit the kennel')
        ->click('.quest-hint a[href^="/kennel"]')
        ->assertSeeIn('.kennel-form .quest-hint', 'Bring a dog home')
        ->click('.quest-hint button:has-text("Skip step")')
        ->assertMissing('.kennel-form .quest-hint')
        ->click('#mobile-menu-toggle')
        ->click('#mobile-navigation a[href="/onboarding"]')
        ->assertSeeIn('#quest-chapter-first-friend', 'Step skipped')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(fullPage: false, filename: 'quest-journal-mobile')
        ->click('#quest-chapter-first-friend button:has-text("Resume step")')
        ->assertDontSeeIn('#quest-chapter-first-friend', 'Step skipped')
        ->click('.quest-controls button:has-text("Turn off hints")')
        ->assertSeeIn('.quest-controls', 'Game hints are off')
        ->click('#quest-chapter-first-friend a[href*="quest=adopt-dog"]')
        ->assertPathIs('/kennel')
        ->assertMissing('.quest-hint')
        ->click('#mobile-menu-toggle')
        ->click('#mobile-navigation a[href="/onboarding"]')
        ->click('.quest-controls button:has-text("Turn on hints")')
        ->assertSeeIn('.quest-controls', 'Game hints are on')
        ->click('#quest-chapter-first-friend a[href*="quest=adopt-dog"]')
        ->assertSeeIn('.kennel-form .quest-hint', 'Bring a dog home')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});
