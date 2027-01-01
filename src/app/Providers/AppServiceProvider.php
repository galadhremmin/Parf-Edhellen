<?php

namespace App\Providers;

use App\Exceptions\DBHandler;
use App\Exceptions\Handler;
use App\Factories\DefaultSystemLanguageFactory;
use App\Helpers\ExternalGlossGroupToInternalUrlResolver;
use App\Helpers\MarkdownParserWrapper;
use App\Interfaces\IComposesWordOfTheDayTweet;
use App\Interfaces\IExternalToInternalUrlResolver;
use App\Interfaces\IFlashcardCandidateProvider;
use App\Interfaces\IJudgesSenseConcepts;
use App\Interfaces\IMarkdownParser;
use App\Interfaces\IPostsTweet;
use App\Interfaces\ISystemLanguageFactory;
use App\Interfaces\IWordNetLexicon;
use App\Models\Initialization\Morphs;
use App\Models\LexicalEntryGroup;
use App\Repositories\AuditTrailRepository;
use App\Repositories\Interfaces\IAuditTrailRepository;
use App\Repositories\Noop\NoopAuditTrailRepository;
use App\Repositories\WordNetRepository;
use App\Services\Flashcards\LexicalEntryCandidateProvider;
use App\ThirdParty\Gemini\GeminiConceptFacade;
use App\ThirdParty\Gemini\GeminiWordOfTheDayFacade;
use App\ThirdParty\X\XApiClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Reference: https://laravel.com/docs/master/migrations#creating-indexes
        Schema::defaultStringLength(191);
        Morphs::map();
        // https://laravel.com/docs/8.x/upgrade#pagination-defaults
        Paginator::useBootstrap();
        // Surface mass assignment of guarded attributes instead of dropping them silently.
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Limits for anything that returns whole entries. The daily allowance is shared by all such routes.
        RateLimiter::for('entries', fn (Request $request) => [
            Limit::perMinute(60)->by('minute:'.$request->route()->uri().':'.$request->ip()),
            Limit::perDay(config('ed.entry_requests_per_day'))->by('day:'.$request->ip()),
        ]);

        RateLimiter::for('entry-searches', fn (Request $request) => [
            Limit::perMinute(30)->by('minute:'.$request->ip()),
            Limit::perDay(config('ed.entry_searches_per_day'))->by('day:'.$request->ip()),
        ]);

        // @markdown method injection
        Blade::directive('markdown', function (string $expression) {
            return "<?php echo(resolve(\App\Helpers\MarkdownParser::class)->text($expression)); ?>";
        });
        Blade::directive('markdownInline', function (string $expression) {
            return "<?php echo(resolve(\App\Helpers\MarkdownParser::class)->line($expression)); ?>";
        });
        Blade::directive('json', function (string $expression) {
            return '<?php echo(resolve(\App\Helpers\BladeHelper::class)->jsonSerialize('.$expression.')); ?>';
        });
        Blade::directive('jsonScript', function (string $expression) {
            return '<?php echo(resolve(\App\Helpers\BladeHelper::class)->jsonSerializeForScript('.$expression.')); ?>';
        });
        Blade::directive('date', function ($expression) {
            return '<?php echo(resolve(\App\Helpers\BladeHelper::class)->createTimeTag('.$expression.')); ?>';
        });
        Blade::directive('number', function ($expression) {
            return '<?php echo(number_format('.$expression.', 0, \'.\', \',\')); ?>';
        });
        Blade::directive('assetpath', function (string $filePath) {
            $root = '/v'.config('ed.version');

            if (empty($filePath)) {
                return $root;
            }

            return $root.($filePath[0] === '/' ? '' : '/').$filePath;
        });
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
        $this->mergeConfigFrom(
            __DIR__.'/../../config/ed.php', 'ed'
        );

        $this->app->singleton(
            \Illuminate\Foundation\Exceptions\Handler::class,
            function ($app) {
                // DB logging isn't by design enabled in CLI
                $handlerType = ! $app->runningInConsole() && config('ed.system_errors_logging')
                    ? DBHandler::class
                    : Handler::class;

                return $app->make($handlerType);
            }
        );

        $this->app->singleton(
            ISystemLanguageFactory::class,
            DefaultSystemLanguageFactory::class
        );

        $this->app->singleton(
            IExternalToInternalUrlResolver::class,
            function () {
                $externalLinks = LexicalEntryGroup::whereNotNull('external_link_format')
                    ->orderBy('id')
                    ->get();

                return new ExternalGlossGroupToInternalUrlResolver($externalLinks);
            }
        );

        $this->app->singleton(
            IMarkdownParser::class,
            MarkdownParserWrapper::class
        );

        $this->app->singleton(
            IAuditTrailRepository::class,
            function ($app) {

                $handlerType = ! $app->runningInConsole()
                    ? AuditTrailRepository::class
                    : NoopAuditTrailRepository::class;

                return $app->make($handlerType);
            }
        );

        $this->app->singleton(
            IComposesWordOfTheDayTweet::class,
            GeminiWordOfTheDayFacade::class,
        );

        $this->app->singleton(
            IPostsTweet::class,
            XApiClient::class,
        );

        $this->app->singleton(
            IFlashcardCandidateProvider::class,
            LexicalEntryCandidateProvider::class,
        );

        $this->app->singleton(
            IWordNetLexicon::class,
            WordNetRepository::class,
        );

        $this->app->singleton(
            IJudgesSenseConcepts::class,
            GeminiConceptFacade::class,
        );
    }
}
