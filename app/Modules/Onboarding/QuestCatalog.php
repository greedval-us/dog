<?php

namespace App\Modules\Onboarding;

use Illuminate\Support\Facades\Config;

/**
 * @phpstan-type QuestStep array{title: string, hint: string, route: string, anchor: string|null, pages: list<string>, event: string, requiresDog: bool}
 * @phpstan-type ChapterDefinition array{title: string, badge: string, steps: array<string, QuestStep>}
 * @phpstan-type QuestChapter array{title: string, badge: string, coins: int, steps: array<string, QuestStep>}
 */
final class QuestCatalog
{
    /** @return array<string, QuestChapter> */
    public static function chapters(): array
    {
        $coins = Config::integer('player-progress.onboarding_chapter_coins');
        $chapters = [];
        foreach (self::definitions() as $id => $chapter) {
            $chapters[$id] = [...$chapter, 'coins' => $coins];
        }

        return $chapters;
    }

    /** @return array<string, ChapterDefinition> */
    private static function definitions(): array
    {
        static $definitions = null;

        return $definitions ??= [
            'first-friend' => self::chapter('Your first dog', 'First friendship', [
                'visit-kennel' => self::step(
                    'Visit the kennel',
                    'Open the kennel to see the breeds available for adoption.',
                    'kennel.index', 'view:kennel.index', null, ['dashboard', 'kennel.index'],
                ),
                'adopt-dog' => self::step(
                    'Bring a dog home',
                    'Choose a breed and age, enter a name and confirm. Your first kennel dog is free.',
                    'kennel.index', 'dog.acquired', 'kennel-breeds', ['kennel.index', 'dashboard'],
                ),
                'play-together' => self::step(
                    'Play together for the first time',
                    'On My dog, choose Play and then Play together. The step counts when the activity finishes.',
                    'dashboard', 'care.play', 'pet-care', requiresDog: true,
                ),
            ]),
            'supplies' => self::chapter('Food and supplies', 'Keeper of the food bowl', [
                'buy-food' => self::step(
                    'Buy a portion of food',
                    'Open Food in the shop, compare prices and buy one pack for your dog.',
                    'shop.index', 'shop.food', 'quest-shop', ['shop.index', 'dashboard'],
                ),
                'inspect-inventory' => self::step(
                    'Find your supplies',
                    'Open your inventory to see your items and how many uses remain.',
                    'inventory.index', 'view:inventory.index',
                ),
                'feed-dog' => self::step(
                    'Serve the first meal',
                    'On My dog, choose Feed, select a portion and confirm. Let the meal finish.',
                    'dashboard', 'care.meal', 'pet-care', requiresDog: true,
                ),
                'offer-water' => self::step(
                    'Offer fresh water',
                    'Choose fresh water under Feed. Watch the hydration meter after the activity finishes.',
                    'dashboard', 'care.water', 'pet-care', requiresDog: true,
                ),
            ]),
            'daily-care' => self::chapter('Walks, grooming and rest', 'Everyday companion', [
                'walk-outside' => self::step(
                    'Go for a walk outside',
                    'Get a collar and a leash from the shop. Choose Walk outside and finish your outing.',
                    'dashboard', 'care.walk', 'pet-care', ['dashboard', 'shop.index'], requiresDog: true,
                ),
                'groom-dog' => self::step(
                    'Freshen up after the walk',
                    'Open grooming and rinse the paws or use a care product. Wait for the action to finish.',
                    'dashboard', 'care.groom', 'pet-care', requiresDog: true,
                ),
                'let-dog-rest' => self::step(
                    'Let your dog rest',
                    'Choose a nap or a long sleep. The energy gain is applied when your dog wakes up.',
                    'dashboard', 'care.rest', 'pet-care', requiresDog: true,
                ),
            ]),
            'training' => self::chapter('Training and skills', 'First-time trainer', [
                'finish-training' => self::step(
                    'Finish a training session',
                    'On My dog open Development. Choose an available exercise, select equipment and finish the session.',
                    'dashboard', 'training', 'quest-tab-attributes', requiresDog: true,
                ),
                'learn-skill' => self::step(
                    'Learn a skill level',
                    'Open Skills, check the requirements and price, then learn an available level with the instructor.',
                    'dashboard', 'skill_training', 'quest-tab-skills', requiresDog: true,
                ),
            ]),
            'health' => self::chapter('Health and boarding', 'Thoughtful caretaker', [
                'visit-clinic' => self::step(
                    'Explore the veterinary clinic',
                    'Open the clinic and check the selected dog\'s health, prevention options and treatment costs.',
                    'veterinarian.index', 'view:veterinarian.index',
                ),
                'vet-visit' => self::step(
                    'Complete a veterinary visit',
                    'Choose an available checkup, vaccination or treatment. Check the price before confirming.',
                    'veterinarian.index', 'veterinary.visit', 'vet-dog', requiresDog: true,
                ),
                'boarding-plan' => self::step(
                    'Choose a boarding preference',
                    'In profile settings compare boarding plans and save your choice. You can leave boarding off.',
                    'profile.edit', 'boarding.saved', 'boarding-plan',
                ),
            ]),
            'work' => self::chapter('Work and income', 'Working partners', [
                'earn-daily-wage' => self::step(
                    'Collect a daily wage',
                    'Open your player card and complete an available daily job. The payment goes to your wallet.',
                    'players.show', 'player.daily-work', 'quest-daily-work',
                ),
                'finish-dog-job' => self::step(
                    'Complete a job with your dog',
                    'On the jobs board select an eligible dog and an assignment. Finish the shift to collect payment.',
                    'dog-work.index', 'work', 'work-dog', requiresDog: true,
                ),
            ]),
            'dog-story' => self::chapter('Appearance and memories', 'Family chronicler', [
                'change-appearance' => self::step(
                    'Choose a portrait or background',
                    'On My dog open appearance options. Apply an available portrait or background to your dog.',
                    'dashboard', 'appearance.applied', 'quest-appearance', requiresDog: true,
                ),
                'discover-thought' => self::step(
                    'Discover a dog thought',
                    'Open History on My dog. Refresh the history when a new thought is available, then read it under Dog’s thoughts.',
                    'dashboard', 'thought.recorded', 'quest-tab-history', requiresDog: true,
                ),
                'inspect-memorial' => self::step(
                    'Find the memorial hall',
                    'Visit the memorial from your player card, even when it is empty. It keeps the stories of dogs who have passed away. Retired dogs stay with you.',
                    'players.memorial.index', 'view:players.memorial.index',
                ),
            ]),
            'events' => self::chapter('Shows and competitions', 'Ring debut', [
                'inspect-event' => self::step(
                    'Read an event programme',
                    'In the calendar open an event to see its discipline, entry conditions, fee and schedule.',
                    'game-events.index', 'view:game-events.show', null, ['game-events.index', 'game-events.show'],
                ),
                'enter-event' => self::step(
                    'Enter an event',
                    'Choose an event your dog qualifies for. Pick the equipment and plan, check the fee and submit your entry. You can edit or withdraw it while registration is open.',
                    'game-events.index', 'event.registered', 'quest-event-entry', ['game-events.index', 'game-events.show'], requiresDog: true,
                ),
                'finish-event' => self::step(
                    'Earn a result with your dog',
                    'When an entered show or competition ends, find the result under Titles on My dog. Results are recorded even without a podium finish.',
                    'dashboard', 'event.result', 'quest-tab-titles', ['dashboard', 'game-events.index', 'game-events.show'], requiresDog: true,
                ),
            ]),
            'breeding' => self::chapter('Pedigrees and breeding', 'Pedigree keeper', [
                'inspect-pedigree' => self::step(
                    'Read your dog\'s pedigree',
                    'Open your dog\'s pedigree and explore the generations. Your first dog\'s tree may show only its own card.',
                    'pets.pedigree', 'view:pets.pedigree', 'pedigree-generations', requiresDog: true,
                ),
                'inspect-breeding' => self::step(
                    'Explore breeding partners',
                    'Compare partners, conditions and prices in Breeding. In your own listings you can offer an eligible dog for mating, set a price or withdraw the offer.',
                    'breeding.index', 'view:breeding.index',
                ),
                'start-litter' => self::step(
                    'Arrange a litter',
                    'When your dog is eligible, choose a compatible partner, review the cost and confirm the mating.',
                    'breeding.index', 'breeding.started', 'quest-breeding', requiresDog: true,
                ),
            ]),
            'puppies' => self::chapter('Puppies and their new homes', 'Puppy guide', [
                'visit-puppies' => self::step(
                    'Visit the puppy nursery',
                    'Open your nursery and check the placement deadline. You can keep a puppy, list it at your price or withdraw an unsold listing. Transfer to the kennel is permanent.',
                    'puppies.index', 'view:puppies.index',
                ),
                'visit-puppy-market' => self::step(
                    'Explore the puppy market',
                    'Open the puppy market to see listings. Bringing a puppy home requires a free place for a dog.',
                    'puppies.market', 'view:puppies.market',
                ),
                'place-puppy' => self::step(
                    'Welcome a puppy',
                    'When you have a free place, keep a puppy from your litter or buy one at the puppy market. Give it a name.',
                    'puppies.index', 'puppy.placed', null, ['puppies.index', 'puppies.market'],
                ),
            ]),
            'kennel-management' => self::chapter('A growing kennel', 'Kennel steward', [
                'unlock-slot' => self::step(
                    'Make room for another dog',
                    'On My dog choose the next locked place, check the currency and price, and unlock it when you are ready.',
                    'dashboard', 'slot.unlocked', 'pet-slots-title',
                ),
                'inspect-market' => self::step(
                    'Explore the adult dog market',
                    'Browse the market and compare asking prices. From My dog you can list a dog or withdraw the listing before sale. Transfer to a shelter permanently frees a slot without payment.',
                    'pet-market.index', 'view:pet-market.index',
                ),
                'inspect-achievements' => self::step(
                    'Open your achievements',
                    'Visit Achievements from your player card to see your milestones, progress and unlocked achievements.',
                    'players.achievements', 'view:players.achievements',
                ),
            ]),
        ];
    }

    /**
     * @param  array<string, QuestStep>  $steps
     * @return ChapterDefinition
     */
    private static function chapter(string $title, string $badge, array $steps): array
    {
        return ['title' => $title, 'badge' => $badge, 'steps' => $steps];
    }

    /**
     * @param  list<string>|null  $pages
     * @return QuestStep
     */
    private static function step(string $title, string $hint, string $route, string $event, ?string $anchor = null, ?array $pages = null, bool $requiresDog = false): array
    {
        return ['title' => $title, 'hint' => $hint, 'route' => $route, 'event' => $event, 'anchor' => $anchor, 'pages' => $pages ?? [$route], 'requiresDog' => $requiresDog];
    }
}
