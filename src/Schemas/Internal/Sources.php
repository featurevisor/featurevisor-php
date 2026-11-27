<?php

namespace Featurevisor\Schemas\Internal;

use Featurevisor\Schemas\MessageInfo;

/**
 * The messages from outside the schema: the form's by message path, and the application's by code.
 *
 * @internal
 */
final class Sources
{
    /** @var array<string, array<string, mixed>> */
    public array $form;
    /** @var array<string, mixed> */
    public array $app;
    public MessageInfo $info;

    /**
     * @param array<string, array<string, mixed>> $form
     * @param array<string, mixed> $app
     */
    public function __construct(array $form, array $app, MessageInfo $info)
    {
        $this->form = $form;
        $this->app = $app;
        $this->info = $info;
    }
}
