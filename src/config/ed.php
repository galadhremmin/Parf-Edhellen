<?php

return [
    'version' => env('ED_VERSION', 1),
    'api_version' => env('ED_API_VERSION', 3),
    'title' => env('ED_SITE_TITLE'),
    'description' => env('ED_SITE_DESCRIPTION'),
    'view_locale' => env('ED_SITE_VIEW_LOCALE'),
    'system_language' => env('ED_SYSTEM_LANGUAGE', 'English'),

    // optional header. Should refer to a blade file.
    'header_view' => env('ED_HEADER_INCLUDE', ''),

    // optional footer. Should refer to a blade file.
    'footer_view' => env('ED_FOOTER_INCLUDE', ''),

    // maximimum avatar size
    'avatar_size' => env('ED_MAX_AVATAR_SIZE', 100),

    // maximum background widths for custom uploads
    'background_width' => env('ED_MAX_BACKGROUND_WIDTH', 1920),
    'background_mobile_width' => env('ED_MAX_BACKGROUND_MOBILE_WIDTH', 768),

    // maximum characters in the account field
    'max_nickname_length' => env('ED_MAX_NICKNAME_LENGTH', 64),

    // default account name for new accounts
    'default_account_name' => env('ED_DEFAULT_ACCOUNT_NAME', 'Account'),

    // maximum number of translations per gloss
    'max_number_of_translations' => env('ED_MAX_TRANSLATIONS', 8),

    // separator for translations
    'gloss_translations_separator' => env('ED_GLOSS_TRANSLATIONS_SEPARATOR', ';').' ' /* deliberate trailing space */,

    // applicable sentence builders
    'required_sentence_builders' => [
        'tengwar' => App\Helpers\SentenceBuilders\TengwarSentenceBuilder::class,
        'latin' => App\Helpers\SentenceBuilders\LatinSentenceBuilder::class,
    ],

    // ISO 639-3 codes by the languages' short names. Tolkien's other languages have none.
    'language_codes' => ['s' => 'sjn', 'q' => 'qya'],

    // how many entries one IP address may fetch through the API a day; well above what reading takes, far
    // below what copying the dictionary takes
    'entry_requests_per_day' => env('ED_ENTRY_REQUESTS_PER_DAY', 2000),
    // lower for searches in the public API, as each returns several entries
    'entry_searches_per_day' => env('ED_ENTRY_SEARCHES_PER_DAY', 500),

    // Sitemap for unlocking sitemap view
    'sitemap_key' => env('ED_SITEMAP_KEY', ''),

    // Logging to database?
    'system_errors_logging' => env('ED_SYSTEM_ERRORS_LOGGING', false),

    'forum_entities' => [
        App\Models\Account::class => App\Http\Discuss\Contexts\AccountContext::class,
        App\Models\Contribution::class => App\Http\Discuss\Contexts\ContributionContext::class,
        App\Models\ForumDiscussion::class => App\Http\Discuss\Contexts\DiscussContext::class,
        App\Models\Sentence::class => App\Http\Discuss\Contexts\SentenceContext::class,
        App\Models\Versioning\LexicalEntryVersion::class => App\Http\Discuss\Contexts\LexicalEntryVersionContext::class,
    ],
    'forum_resultset_max_length' => 10,
    'forum_thread_resultset_max_length' => 15,
    'forum_pagination_max_pages' => 6,
    'forum_pagination_first_page_number' => 1, // This should really never have to change.

    // Identity providers: name_identifier => implementation of App\Interfaces\IIdentityProvider. Each also
    // needs its row in `authorization_providers` (name, logo) to appear on the login page; a provider missing
    // here can't be signed in with, which is how a retired one (Facebook) is retired.
    'identity_providers' => array_filter([
        'google' => App\Security\Identity\GoogleIdentityProvider::class, // vouches through `email_verified`
        'live' => App\Security\Identity\SocialiteIdentityProvider::class, // Microsoft: never trusted with the address
        'discord' => App\Security\Identity\SocialiteIdentityProvider::class,
        'twitter' => App\Security\Identity\SocialiteIdentityProvider::class,

        // A sign-in form that lets you be anyone: for trying out account linking and e-mail verification
        // locally. Off unless ED_TEST_IDENTITY_PROVIDER=true, and refuses to run outside APP_ENV=local.
        // Run `php artisan ed:test-identity-provider` once to add it to the login page.
        'test' => env('ED_TEST_IDENTITY_PROVIDER', false)
            ? App\Security\Identity\TestIdentityProvider::class
            : null,
    ]),

    // The welcome checklist on a new member's own profile (App\Services\WelcomeChecklist), shown in this
    // order. Each step names where its action leads; its wording is in lang/<locale>/welcome.php.
    'welcome' => [
        'profile' => [
            'name' => ['route' => 'author.edit-profile'],
            'avatar' => ['route' => 'author.edit-profile'],
            'introduction' => ['route' => 'author.edit-profile'],
            'background' => ['route' => 'author.edit-profile'],
        ],
        'community' => [
            'contribution' => ['route' => 'contribution.create', 'parameters' => ['morph' => 'lexical_entry']],
            'discuss' => ['route' => 'discuss.index'],
        ],
    ],

    // book configuration, including resolvers.
    // NOTE: when adding new entities, ensure that the following files are available:
    //       1. resources/views/book/<morph alias>/index.blade.php
    //       2. resources/assets/ts/apps/book-browser/<frontend alias>/index.ts.
    'book_entities' => [
        App\Models\LexicalEntry::class => [
            'group_id' => App\Models\SearchKeyword::SEARCH_GROUP_DICTIONARY,
            'resolver' => App\Repositories\SearchIndexResolvers\GlossSearchIndexResolver::class,
            'intl_name' => 'glossary',
            'discuss_entity_type' => App\Models\Versioning\LexicalEntryVersion::class,
        ],
        App\Models\ForumPost::class => [
            'group_id' => App\Models\SearchKeyword::SEARCH_GROUP_FORUM_POST,
            'resolver' => App\Repositories\SearchIndexResolvers\ForumPostSearchIndexResolver::class,
            'intl_name' => 'discuss',
            'discuss_entity_type' => null, // defaults to entity type
        ],
        App\Models\SentenceFragment::class => [
            'group_id' => App\Models\SearchKeyword::SEARCH_GROUP_SENTENCE,
            'resolver' => App\Repositories\SearchIndexResolvers\SentenceSearchIndexResolver::class,
            'intl_name' => 'sentence',
            'discuss_entity_type' => null, // default to entity type
        ],
    ],
    'book_group_id_to_book_entities' => [
        // This is just a fast lookup table used by the search index repository. It should mirror the `book_entities` configuration
        // The entirety of the search index must be rebuilt if you change the order of these entries!
        App\Models\SearchKeyword::SEARCH_GROUP_DICTIONARY => App\Models\LexicalEntry::class,
        App\Models\SearchKeyword::SEARCH_GROUP_FORUM_POST => App\Models\ForumPost::class,
        App\Models\SearchKeyword::SEARCH_GROUP_SENTENCE => App\Models\SentenceFragment::class,
    ],

    // sentence repository configuration
    'sentence_repository_maximum_fragments' => env('ED_SENTENCE_REPOSITORY_MAXIMUM_FRAGMENTS', 100),

    // gloss repository configuration
    'gloss_repository_maximum_results' => env('ED_LEXICAL_ENTRIES_MAXIMUM_RESULTS', 1000),

    // maximum number of descendant leaves BookAdapter::adaptDerivatives() will render for a
    // heavily-cited root (e.g. a common sound-root with many attested descendants). Only applies
    // at precompute time (RebuildLexicalEntryDerivationData) — there's no live computation to
    // bound anymore.
    'book_derivatives_maximum_leaves' => env('ED_LEXICAL_ENTRIES_MAXIMUM_LEAVES', 150),

    // Speech::name values that mark a lexical entry as a root (e.g. √GAL) rather than an
    // ordinary word — used by BookAdapter::adaptDerivations() to flag root ancestors so the
    // frontend renders them via RootForm ("√" + uppercase) instead of a plain word.
    'book_root_speech_names' => explode(',', env('ED_BOOK_ROOT_SPEECH_NAMES', 'root')),

    // Placeholder translations that stand in for "we do not know what this means". They must never
    // be offered as a flashcard answer or distractor. Previously hard coded inside the flashcard
    // distractor SQL.
    'flashcard_excluded_translations' => ['?', '', '[unglossed]', '(unglossed)'],

    // search index repository configuration
    'search_index_expands_english_infinitives' => true,

    'blocked_ips_due_to_violations' => explode(',', env('ED_BLOCKED_IPS', '')),

    'restricted_profile_ids' => explode(',', env('ED_RESTRICTED_PROFILE_IDS', '')),

    // Tweet word of the day — cron expression controlling when ed:tweet-word-of-the-day runs.
    // Set to an empty string to disable scheduling entirely.
    'tweet_word_of_day_cron' => env('ED_TWEET_CRON', '0 12 * * *'), // noon UTC daily by default

    // Performance monitoring
    'expensive_request_threshold' => env('ED_EXPENSIVE_REQUEST_THRESHOLD', 2000), // milliseconds
    'expensive_request_post_logging_routes' => explode(',', env('ED_EXPENSIVE_REQUEST_POST_LOGGING_ROUTES', 'api.book.entities,api.book.find')),

    // Google Recaptcha
    'recaptcha' => [
        'key' => env('GOOGLE_RECAPTCHA_KEY', null),
        'project' => env('GOOGLE_RECAPTCHA_PROJECT', null),
        'sitekey' => env('GOOGLE_RECAPTCHA_SITEKEY', null),
    ],
];
