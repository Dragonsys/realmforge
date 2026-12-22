<?php

declare(strict_types=1);

namespace RealmForge\Core;

/**
 * How the worker talks to the language model's endpoint (docs/CORE_SPEC.md#the-language-model-driver): one JSON post, one answer.
 * An implementation posts $body to $url with $headers, checks the server's certificate, follows no redirect, gives up after $timeout
 * seconds and reads at most MAX_BODY bytes of the answer. It never throws and never puts a header in its error text: a failure
 * comes back as a ListReply with status 0 and an error. Tests use a fake, so no test ever calls a provider.
 */
interface LlmTransport
{
    /** A chat answer with its tool calls is a few KB; this leaves room for a long reply and no more. */
    public const MAX_BODY = 262144;

    /** @param list<string> $headers each as `Name: value` */
    public function post(string $url, string $body, array $headers, int $timeout): ListReply;
}
