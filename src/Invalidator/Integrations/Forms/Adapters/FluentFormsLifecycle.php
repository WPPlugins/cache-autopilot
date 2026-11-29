<?php
declare(strict_types=1);

namespace Ekesto\CacheInvalidator\Integrations\Forms\Adapters;

use Closure;
use Ekesto\CacheInvalidator\Core\Lifecycle;
use Ekesto\CacheInvalidator\Support\Debug;
use FluentForm\App\Models\Form;
use FluentForm\App\Models\FormMeta;
use FluentForm\App\Modules\Acl\Acl;
use Throwable;
use WeakMap;
use WP_REST_Request;

/** Pair persistence observations within each Fluent Forms write. */
final class FluentFormsLifecycle
{
    private const AJAX_ACTIONS = [
        'fluentform-save-settings-general-formSettings' => 'settings',
        'ff_store_landing_page_settings' => 'landing_settings',
    ];

    private const GENERAL_META_KEYS = [
        'formSettings', 'advancedValidationSettings', 'conv_form_per_step_save', 'conv_form_resume_from_last_step',
    ];

    private Closure $dispatch;

    /** @var WeakMap<Form,array<string,mixed>> */
    private WeakMap $updates;

    /** @var WeakMap<WP_REST_Request,int> */
    private WeakMap $rest;

    /** @var array<int,array{id:int,event:string,hook:string,before:?array}> */
    private array $scopes = [];
    private int $sequence = 0;

    /** @var int[] */
    private array $ajax = [];

    /** @var array<int,int|null> IDs awaiting a native creation or duplication completion. */
    private array $newForms = [];

    /** @var array<int,true> Creation completions already consumed for these unique row IDs. */
    private array $completedCreations = [];

    /** @var array<int,array<string,mixed>> */
    private array $deletions = [];

    /** @var array<int,array<string,mixed>> */
    private array $general = [];

    /**
     * Build a request-local observer.
     *
     * @param callable $dispatch Forms manager callback.
     */
    public function __construct(callable $dispatch)
    {
        $this->dispatch = Closure::fromCallable($dispatch);
        $this->updates = new WeakMap();
        $this->rest = new WeakMap();
    }

    /** Register native persistence and scoped request observers. @return void */
    public function registerHooks(): void
    {
        Form::created(function (Form $form): void {
            $id = (int) $form->id;
            if ($id <= 0) {
                return;
            }
            $scope = array_key_last($this->scopes);
            $this->newForms[$id] = $scope !== null && in_array($this->scopes[$scope]['event'], ['create', 'duplicate'], true)
                ? $scope
                : null;
        });

        Form::updating(function (Form $form): void {
            $id = (int) $form->id;
            unset($this->updates[$form]);
            if (!array_key_exists($id, $this->newForms) && !$this->isScoped($id, 'convert')) {
                $before = $this->capture($id);
                if ($before !== null) {
                    $this->updates[$form] = $before;
                }
            }
        });

        Form::updated(function (Form $form): void {
            if (isset($this->updates[$form])) {
                $before = $this->updates[$form];
                unset($this->updates[$form]);
                $this->finish((int) $form->id, $before, 'update', 'eloquent.updated: ' . Form::class);
            }
        });

        add_action('fluentform/inserted_new_form', fn($id) => $this->completeCreation((int) $id, 'create', 'fluentform/inserted_new_form'), PHP_INT_MAX);
        add_action('fluentform/form_duplicated', fn($id) => $this->completeCreation((int) $id, 'duplicate', 'fluentform/form_duplicated'), PHP_INT_MAX);

        $captureGeneral = function (FormMeta $meta): void {
            $id = (int) $meta->form_id;
            if (in_array($meta->meta_key, self::GENERAL_META_KEYS, true)
                && !array_key_exists($id, $this->newForms) && !$this->isScoped($id)) {
                $this->general[$id] ??= $this->capture($id);
            }
        };
        FormMeta::creating($captureGeneral);
        FormMeta::updating($captureGeneral);

        add_action('fluentform/after_save_form_settings', function ($id): void {
            $id = (int) $id;
            $before = $this->general[$id] ?? null;
            unset($this->general[$id]);
            $this->finish($id, $before, 'settings', 'fluentform/after_save_form_settings');
        }, PHP_INT_MAX);

        add_action('fluentform/before_form_delete', function ($id): void {
            $id = (int) $id;
            if (!$this->isScoped($id)) {
                $this->deletions[$id] = $this->capture($id);
            }
        }, 1);

        add_action('fluentform/after_form_delete', function ($id): void {
            $id = (int) $id;
            $before = $this->deletions[$id] ?? null;
            unset($this->deletions[$id]);
            $this->finish($id, $before, 'delete', 'fluentform/after_form_delete');
        }, PHP_INT_MAX);

        foreach (self::AJAX_ACTIONS as $action => $event) {
            $hook = 'wp_ajax_' . $action;
            add_action($hook, fn() => $this->beginAjax($event, $hook), 1, 0);
        }

        add_filter('wp_die_ajax_handler', [$this, 'finishAjax'], PHP_INT_MAX - 1);
        add_filter('rest_request_before_callbacks', [$this, 'beginRest'], 10, 3);
        add_filter('rest_request_after_callbacks', [$this, 'finishRest'], PHP_INT_MAX, 3);
        add_action('shutdown', [$this, 'finishPending'], 20, 0);
    }

    /**
     * Observe only an authenticated AJAX mutation of a specific form.
     *
     * @param string $event Fluent Forms operation.
     * @param string $hook AJAX action hook name.
     * @return void
     */
    private function beginAjax(string $event, string $hook): void
    {
        if (!function_exists('wpFluentForm') || !class_exists(Acl::class)) {
            return;
        }

        $request = wpFluentForm()->request;
        $id = self::formId($request->get('form_id'));
        $nonce = $request->get('fluent_forms_admin_nonce');
        if ($id > 0 && $this->canReadForm($id)
            && is_string($nonce) && wp_verify_nonce($nonce, 'fluent_forms_admin_nonce')) {
            $this->ajax[] = $this->begin($id, $event, $hook);
        }
    }

    /**
     * Compare database state at AJAX termination regardless of response status.
     *
     * @param mixed $handler WordPress AJAX termination handler.
     * @return mixed
     */
    public function finishAjax($handler)
    {
        $token = end($this->ajax);
        if ($token !== false && isset($this->scopes[$token]) && doing_action($this->scopes[$token]['hook'])) {
            array_pop($this->ajax);
            $this->finishScope($token);
        }
        return $handler;
    }

    /**
     * Snapshot an authorized Fluent Forms REST write before its controller runs.
     *
     * @param mixed $response Existing REST response.
     * @param array<string,mixed> $handler Selected route handler.
     * @param WP_REST_Request $request Request being dispatched.
     * @return mixed
     */
    public function beginRest($response, array $handler, WP_REST_Request $request)
    {
        if ($response !== null || !class_exists(Acl::class) || isset($this->rest[$request])) {
            return $response;
        }

        $route = rtrim($request->get_route(), '/');
        $method = $request->get_method();
        $event = match (true) {
            $method === 'POST' && $route === '/fluentform/v1/forms' => 'create',
            $method === 'POST' && preg_match('~^/fluentform/v1/forms/[0-9]+/duplicate$~D', $route) === 1 => 'duplicate',
            $method === 'DELETE' && preg_match('~^/fluentform/v1/forms/[0-9]+$~D', $route) === 1 => 'delete',
            $method === 'POST' && preg_match('~^/fluentform/v1/forms/[0-9]+/convert$~D', $route) === 1 => 'convert',
            $method === 'POST' && preg_match('~^/fluentform/v1/settings/[0-9]+/general$~D', $route) === 1 => 'settings',
            $method === 'POST' && preg_match('~^/fluentform/v1/settings/[0-9]+$~D', $route) === 1
                && in_array($request->get_param('meta_key'), self::GENERAL_META_KEYS, true) => 'settings',
            $method === 'POST' && preg_match('~^/fluentform/v1/settings/[0-9]+/store-conversational-design$~D', $route) === 1 => 'conversational_settings',
            default => '',
        };
        if ($event === '') {
            return $response;
        }

        $id = self::formId($request->get_url_params()['form_id'] ?? null);
        if (($event === 'create' || $id > 0) && $this->canReadForm($id)) {
            $this->rest[$request] = $this->begin($id, $event, 'rest_request_after_callbacks');
        }
        return $response;
    }

    /**
     * Reconcile that particular REST write, including confirmed partial persistence.
     *
     * @param mixed $response Existing REST response.
     * @param array<string,mixed> $handler Selected route handler.
     * @param WP_REST_Request $request Request being dispatched.
     * @return mixed
     */
    public function finishRest($response, array $handler, WP_REST_Request $request)
    {
        if (isset($this->rest[$request])) {
            $token = $this->rest[$request];
            unset($this->rest[$request]);
            $this->finishScope($token);
        }
        return $response;
    }

    /** Reconcile writes whose completion hook was skipped, without scheduling new work. @return void */
    public function finishPending(): void
    {
        if (!$this->scopes && !$this->newForms && !$this->general && !$this->deletions) {
            return;
        }

        foreach (array_reverse(array_keys($this->scopes)) as $token) {
            $this->finishScope($token);
        }
        $this->ajax = [];
        foreach (array_keys($this->newForms) as $id) {
            $this->completeCreation($id, 'create', 'shutdown');
        }
        foreach (['settings' => $this->general, 'delete' => $this->deletions] as $event => $pending) {
            foreach ($pending as $id => $before) {
                $this->finish($id, $before, $event, 'shutdown');
            }
        }
        $this->general = [];
        $this->deletions = [];
    }

    /**
     * Remember a write boundary and capture its current values if it modifies an existing form.
     *
     * @param int $id Existing form ID or zero for creation.
     * @param string $event Fluent Forms operation.
     * @param string $hook Source hook for diagnostics.
     * @return int
     */
    private function begin(int $id, string $event, string $hook): int
    {
        $token = ++$this->sequence;
        $this->scopes[$token] = [
            'id' => $id,
            'event' => $event,
            'hook' => $hook,
            'before' => in_array($event, ['create', 'duplicate'], true) ? null : $this->capture($id),
        ];
        return $token;
    }

    /**
     * Check whether an enclosing request boundary owns persistence for the form.
     *
     * @param int $id Fluent Forms row ID.
     * @param string|null $event Restrict the check to a specific kind of write.
     * @return bool
     */
    private function isScoped(int $id, ?string $event = null): bool
    {
        foreach ($this->scopes as $scope) {
            if ($scope['id'] === $id && ($event === null || $scope['event'] === $event)
                && !in_array($scope['event'], ['create', 'duplicate'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Close one request boundary and consume only its own observations.
     *
     * @param int $token Request-local write token.
     * @return void
     */
    private function finishScope(int $token): void
    {
        $scope = $this->scopes[$token];
        unset($this->scopes[$token]);
        if (in_array($scope['event'], ['create', 'duplicate'], true)) {
            foreach ($this->newForms as $id => $owner) {
                if ($owner === $token) {
                    $this->completeCreation($id, $scope['event'], $scope['hook']);
                }
            }
            return;
        }
        $this->finish($scope['id'], $scope['before'], $scope['event'], $scope['hook']);
    }

    /**
     * Consume a creation or duplication once, after its metadata writes have settled.
     *
     * @param int $id Inserted form ID.
     * @param string $event Creation event.
     * @param string $hook Source hook.
     * @return void
     */
    private function completeCreation(int $id, string $event, string $hook): void
    {
        unset($this->newForms[$id]);
        if ($id > 0 && !isset($this->completedCreations[$id])) {
            $this->completedCreations[$id] = true;
            $this->finish($id, [], $event, $hook);
        }
    }

    /**
     * Compare relevant persisted data and submit a single internal Forms event.
     *
     * @param int $id Fluent Forms row ID.
     * @param array<string,mixed>|null $before Previous state, or null if unavailable.
     * @param string $event Fluent Forms operation.
     * @param string $hook Source hook.
     * @return void
     */
    private function finish(int $id, ?array $before, string $event, string $hook): void
    {
        if ($before === null || (defined('ABSPATH') && Lifecycle::isSensitiveRequest())
            || did_action('upgrader_process_complete') || doing_action('upgrader_pre_install') || doing_action('upgrader_post_install')) {
            return;
        }

        $after = $this->capture($id);
        if ($after === null || $before === $after) {
            return;
        }
        if (in_array($event, ['settings', 'landing_settings', 'conversational_settings'], true)
            && ($before['metadata_fingerprint'] ?? null) === ($after['metadata_fingerprint'] ?? null)
            && ($before['pretty_rewrite_registered'] ?? false) === ($after['pretty_rewrite_registered'] ?? false)
            && ($before['pretty_rewrite_owned'] ?? false) === ($after['pretty_rewrite_owned'] ?? false)) {
            return;
        }
        if ($event === 'update' && ($before['form_fingerprint'] ?? null) === ($after['form_fingerprint'] ?? null)) {
            return;
        }

        try {
            ($this->dispatch)('fluent_forms', (string) $id, [
                'event' => $event,
                'source_hook' => $hook,
                FluentFormsAdapter::STATE_CONTEXT => ['before' => $before, 'after' => $after],
            ]);
        } catch (Throwable $error) {
            Debug::warn('Fluent Forms change processing failed', ['form_id' => $id, 'exception' => get_class($error)]);
        }
    }

    /**
     * Distinguish a missing form from a failed state read.
     *
     * @param int $id Fluent Forms row ID.
     * @return array<string,mixed>|null
     */
    private function capture(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        try {
            return FluentFormsState::read($id);
        } catch (Throwable $error) {
            Debug::warn('Fluent Forms persisted state could not be read', ['form_id' => $id, 'exception' => get_class($error)]);
            return null;
        }
    }

    /**
     * Check Fluent Forms permissions before reading an externally selected form.
     *
     * @param int $id Form ID, or zero for creation.
     * @return bool
     */
    private function canReadForm(int $id): bool
    {
        try {
            return Acl::hasPermission('fluentform_forms_manager', $id ?: false);
        } catch (Throwable $error) {
            Debug::warn('Fluent Forms permission could not be checked', ['form_id' => $id, 'exception' => get_class($error)]);
            return false;
        }
    }

    /**
     * Validate an ID from an external request.
     *
     * @param mixed $value Raw form ID.
     * @return int
     */
    private static function formId($value): int
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value))) ? max(0, (int) $value) : 0;
    }
}
