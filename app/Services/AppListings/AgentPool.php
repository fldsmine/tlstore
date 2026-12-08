<?php

declare(strict_types=1);

namespace App\Services\AppListings;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Holds the configured AI agents and decides the order they are tried in.
 *
 * Agents are picked in weighted random order, so a run spreads its work across
 * whatever keys you have configured. When one throws — a dead key, a timeout,
 * malformed JSON, a listing that fails validation — the pool quietly moves on
 * to the next agent and keeps the error for the summary.
 */
class AgentPool
{
    public function __construct(private readonly AgentClient $client)
    {
    }

    /**
     * Agents that can actually be called right now, in weighted random order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function candidates(?string $only = null): array
    {
        $agents = [];

        foreach ((array) config('ai-listings.agents', []) as $agent) {
            if (! is_array($agent) || ! $this->isReady($agent)) {
                continue;
            }

            if ($only !== null && $only !== '' && strcasecmp((string) ($agent['name'] ?? ''), $only) !== 0) {
                continue;
            }

            $agents[] = $agent;
        }

        return $this->weightedShuffle($agents);
    }

    /**
     * Every agent in `config/ai-listings.php`, in the order it is configured.
     *
     * The console lists these — including the ones with no key yet — because an
     * operator needs to see what is missing before wondering why a run skipped
     * an agent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function configured(): array
    {
        $agents = [];

        foreach ((array) config('ai-listings.agents', []) as $agent) {
            if (! is_array($agent) || blank($agent['name'] ?? null)) {
                continue;
            }

            $agents[] = $agent;
        }

        return $agents;
    }

    /** One agent by configured name, case-insensitively. */
    public function find(string $name): ?array
    {
        foreach ($this->configured() as $agent) {
            if (strcasecmp((string) $agent['name'], $name) === 0) {
                return $agent;
            }
        }

        return null;
    }

    public function isReady(array $agent): bool
    {
        return $this->readiness($agent) === null;
    }

    /**
     * Why an agent cannot be called, or null when it can.
     *
     * This is the single definition of "ready" — `candidates()` filters on it
     * and the console prints it, so the page can never offer a button the
     * command would refuse.
     */
    public function readiness(array $agent): ?string
    {
        if (($agent['enabled'] ?? true) === false) {
            return 'Disabled in config/ai-listings.php.';
        }

        if (blank($agent['api_key'] ?? null)) {
            return 'No API key. Set '.$this->keyHint($agent).' in the environment file.';
        }

        if (blank($agent['model'] ?? null)) {
            return 'No model configured for this agent.';
        }

        return null;
    }

    /**
     * The environment variable that usually carries an agent's key.
     *
     * A custom agent name wins no prize here — it falls back to a generic hint
     * rather than pointing an operator at the wrong variable.
     */
    private function keyHint(array $agent): string
    {
        $name = strtolower((string) ($agent['name'] ?? ''));

        $known = [
            'openai' => 'OPENAI_API_KEY',
            'anthropic' => 'ANTHROPIC_API_KEY',
            'gemini' => 'GEMINI_API_KEY',
            'groq' => 'GROQ_API_KEY',
            'openrouter' => 'OPENROUTER_API_KEY',
            'deepseek' => 'DEEPSEEK_API_KEY',
            'mistral' => 'MISTRAL_API_KEY',
        ];

        foreach ($known as $needle => $variable) {
            if (str_contains($name, $needle)) {
                return $variable;
            }
        }

        return 'the agent\'s API key';
    }

    /**
     * Run the work against the first agent that succeeds.
     *
     * @param  array<int, array<string, mixed>>  $agents
     * @param  callable(array<string, mixed>): array<int, array<string, mixed>>  $work
     * @return array{agent: array<string, mixed>, result: array<int, array<string, mixed>>, attempts: array<int, array{agent: string, error: string}>, used: array<int, string>}
     */
    public function attempt(array $agents, callable $work): array
    {
        $attempts = [];
        $used = [];

        foreach ($agents as $agent) {
            $name = (string) ($agent['name'] ?? 'unnamed');
            $model = (string) ($agent['model'] ?? 'unknown-model');
            $used[] = $name;

            try {
                $result = $work($agent);

                return [
                    'agent' => $agent,
                    'result' => $result,
                    'attempts' => $attempts,
                    'used' => $used,
                ];
            } catch (Throwable $error) {
                $message = AgentClient::describe($error);
                $attempts[] = ['agent' => $name, 'error' => $message];

                Log::warning('AI listing agent failed; trying the next one.', [
                    'agent' => $name,
                    'model' => $model,
                    'driver' => $agent['driver'] ?? null,
                    'error' => $message,
                ]);
            }
        }

        $reasons = collect($attempts)
            ->map(fn (array $attempt): string => $attempt['agent'].': '.$attempt['error'])
            ->implode(' | ');

        throw new RuntimeException(
            'No AI agent could produce valid listings. '.($attempts === [] ? 'Nothing was configured.' : $reasons)
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $agents
     * @return array<int, array<string, mixed>>
     */
    private function weightedShuffle(array $agents): array
    {
        $bag = [];

        foreach ($agents as $agent) {
            $weight = max(1, (int) ($agent['weight'] ?? 1));

            for ($i = 0; $i < $weight; $i++) {
                $bag[] = $agent;
            }
        }

        shuffle($bag);

        $seen = [];
        $ordered = [];

        foreach ($bag as $agent) {
            $name = (string) ($agent['name'] ?? '');

            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $ordered[] = $agent;
        }

        return $ordered;
    }
}
