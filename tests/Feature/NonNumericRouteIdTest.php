<?php

namespace Tests\Feature;

use App\Models\Automation;
use App\Models\Block;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\EmailIdentity;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\MailList;
use App\Models\Newsletter;
use App\Models\Segment;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\WebhookEndpoint;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * A dashboard URL with a non-numeric model id (for example `/lists/abc`)
 * must show the 404 page. Before the fix, routes with an `int` controller
 * argument gave a 500 error.
 */
class NonNumericRouteIdTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: Closure(User): array<string, int>}>
     */
    public static function modelPages(): array
    {
        return [
            'lists.show' => ['lists.show', static fn (User $user): array => ['list' => MailList::factory()->for($user)->create()->id]],
            'lists.edit' => ['lists.edit', static fn (User $user): array => ['list' => MailList::factory()->for($user)->create()->id]],
            'segments.show' => ['segments.show', static fn (User $user): array => ['segment' => Segment::factory()->create(['client_id' => $user->client_id])->id]],
            'segments.edit' => ['segments.edit', static fn (User $user): array => ['segment' => Segment::factory()->create(['client_id' => $user->client_id])->id]],
            'contacts.show' => ['contacts.show', static fn (User $user): array => ['contact' => Contact::factory()->for($user)->create()->id]],
            'email-templates.edit' => ['email-templates.edit', static fn (User $user): array => ['emailTemplate' => EmailTemplate::factory()->for($user)->create()->id]],
            'blocks.edit' => ['blocks.edit', static fn (User $user): array => ['block' => Block::factory()->for($user)->create()->id]],
            'email-logs.show' => ['email-logs.show', static fn (User $user): array => ['emailLogId' => EmailLog::factory()->create(['client_id' => $user->client_id])->id]],
            'newsletters.show' => ['newsletters.show', static fn (User $user): array => ['newsletter' => Newsletter::factory()->for($user)->create()->id]],
            'automations.edit' => ['automations.edit', static fn (User $user): array => ['automation' => Automation::factory()->for($user)->create()->id]],
            'visual-automations.show' => ['visual-automations.show', static fn (User $user): array => ['visualAutomation' => VisualAutomation::factory()->for($user)->create()->id]],
            'sequences.show' => ['sequences.show', static fn (User $user): array => ['sequence' => Sequence::factory()->for($user)->create()->id]],
            'sequences.steps.show' => ['sequences.steps.show', static function (User $user): array {
                $step = SequenceStep::factory()->for(Sequence::factory()->for($user))->create();

                return ['sequence' => $step->sequence_id, 'sequenceStep' => $step->id];
            }],
            'contact-mails.show' => ['contact-mails.show', static fn (User $user): array => ['contactMail' => ContactMail::factory()->for(Contact::factory()->for($user))->create()->id]],
            'identities.show' => ['identities.show', static fn (User $user): array => ['emailIdentity' => EmailIdentity::factory()->for($user)->create()->id]],
            'webhooks.show' => ['webhooks.show', static fn (User $user): array => ['webhookEndpointId' => WebhookEndpoint::factory()->for($user)->create()->id]],
        ];
    }

    /**
     * @param  Closure(User): array<string, int>  $makeParameters
     */
    #[DataProvider('modelPages')]
    public function test_a_page_shows_for_an_existing_id_and_gives_404_for_a_non_numeric_id(string $routeName, Closure $makeParameters): void
    {
        $user = User::factory()->create();
        $parameters = $makeParameters($user);

        $this->actingAs($user)->get(route($routeName, $parameters))->assertOk();

        foreach (array_keys($parameters) as $name) {
            $path = $this->pathFor($routeName, array_merge($parameters, [$name => 'abc']));

            $this->actingAs($user)->get($path)->assertNotFound();
        }
    }

    /**
     * Each app route outside the API that takes a model id must answer 404
     * for a non-numeric id, with every HTTP method. A parameter that the
     * handler declares as `string`, or that the route binds by another
     * column (for example `{user:uuid}`), is not a model id. A new route
     * with an id parameter fails here until it has a numeric pattern.
     */
    public function test_every_web_route_with_a_model_id_gives_404_for_a_non_numeric_id(): void
    {
        $owner = User::factory()->owner()->create();
        $checked = 0;
        $failures = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (! $this->isAppWebRoute($route)) {
                continue;
            }

            foreach ($this->modelIdParameters($route) as $name) {
                $parameters = array_fill_keys($route->parameterNames(), '1');
                $parameters[$name] = 'abc';
                $path = $this->replaceParameters($route->uri(), $parameters);
                $method = $route->methods()[0];

                $status = $this->actingAs($owner)->call($method, $path)->getStatusCode();

                if ($status !== 404) {
                    $failures[] = "{$method} {$path} gave {$status}";
                }
                $checked++;
            }
        }

        $this->assertSame([], $failures);
        $this->assertGreaterThan(50, $checked);
    }

    private function isAppWebRoute(Route $route): bool
    {
        $controller = $route->getAction('controller');

        return is_string($controller)
            && str_starts_with($controller, 'App\\Http\\Controllers\\')
            && ! str_starts_with($route->uri(), 'api/')
            && $route->parameterNames() !== [];
    }

    /**
     * @return list<string>
     */
    private function modelIdParameters(Route $route): array
    {
        $stringParameters = [];

        foreach ($route->signatureParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                $stringParameters[] = $parameter->getName();
            }
        }

        return array_values(array_filter(
            $route->parameterNames(),
            fn (string $name): bool => ! in_array($name, $stringParameters, true) && $route->bindingFieldFor($name) === null,
        ));
    }

    /**
     * @param  array<string, int|string>  $parameters
     */
    private function pathFor(string $routeName, array $parameters): string
    {
        return $this->replaceParameters(RouteFacade::getRoutes()->getByName($routeName)->uri(), $parameters);
    }

    /**
     * @param  array<string, int|string>  $parameters
     */
    private function replaceParameters(string $uri, array $parameters): string
    {
        foreach ($parameters as $name => $value) {
            $uri = str_replace('{'.$name.'}', (string) $value, $uri);
        }

        return '/'.$uri;
    }
}
