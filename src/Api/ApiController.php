<?php
declare(strict_types=1);

namespace App\Api;

use App\Core\Container;
use App\Core\Config;
use App\Services\AuthorizationService;
use App\Services\ChannelService;
use App\Services\PostService;
use App\Services\UserService;

/**
 * REST API Controller
 *
 * Provides programmatic access to bot features
 */
class ApiController
{
    private Container $container;

    /** @var array<string,int> map of API key => owning Telegram user id */
    private array $apiKeys = [];

    public function __construct(Container $container)
    {
        $this->container = $container;
        $this->apiKeys = $this->loadApiKeys();
    }

    /**
     * Handle API request
     */
    public function handle(string $method, string $endpoint, array $data, string $apiKey): array
    {
        // Resolve the API key to a user. Fails closed: if no keys are
        // configured, or the key is unknown, the request is rejected.
        $userId = $this->getUserFromApiKey($apiKey);

        if ($userId === null) {
            return $this->error('Invalid API key', 401);
        }

        // Route to appropriate handler
        switch ($endpoint) {
            case '/channels':
                return $method === 'GET' ? $this->listChannels($userId) : $this->error('Method not allowed', 405);

            case '/posts':
                if ($method === 'POST') {
                    return $this->createPost($userId, $data);
                } elseif ($method === 'GET') {
                    return $this->listPosts($userId, $data);
                }
                return $this->error('Method not allowed', 405);

            case '/schedule':
                return $method === 'POST' ? $this->schedulePost($userId, $data) : $this->error('Method not allowed', 405);

            default:
                return $this->error('Endpoint not found', 404);
        }
    }

    /**
     * List user's channels
     */
    private function listChannels(int $userId): array
    {
        $channelService = $this->container->make(ChannelService::class);
        $channels = $channelService->getUserChannels($userId, 0, 100);

        return $this->success($channels);
    }

    /**
     * Create post via API
     */
    private function createPost(int $userId, array $data): array
    {
        if (!isset($data['channel_id']) || !isset($data['content'])) {
            return $this->error('Missing required fields', 400);
        }

        if (!$this->userCanPost($userId, (int)$data['channel_id'])) {
            return $this->error('Access denied for this channel', 403);
        }

        $telegram = $this->container->make(\App\Telegram\Client::class);
        $postService = $this->container->make(PostService::class);

        try {
            $result = $telegram->sendMessage([
                'chat_id' => $data['channel_id'],
                'text' => $data['content']
            ]);

            if ($result) {
                $postId = $postService->createPost(
                    $data['channel_id'],
                    $result['message_id'],
                    $userId,
                    ['content_type' => 'text', 'content' => $data['content']]
                );

                return $this->success(['post_id' => $postId, 'message_id' => $result['message_id']]);
            }

            return $this->error('Failed to create post', 500);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    /**
     * List posts
     */
    private function listPosts(int $userId, array $params): array
    {
        if (!isset($params['channel_id'])) {
            return $this->error('channel_id required', 400);
        }

        if (!$this->userCanPost($userId, (int)$params['channel_id'])) {
            return $this->error('Access denied for this channel', 403);
        }

        $postService = $this->container->make(PostService::class);
        $posts = $postService->getChannelPosts($params['channel_id'], 0, 50);

        return $this->success($posts);
    }

    /**
     * Schedule post via API
     */
    private function schedulePost(int $userId, array $data): array
    {
        if (!isset($data['channel_id']) || !isset($data['content']) || !isset($data['schedule_time'])) {
            return $this->error('Missing required fields', 400);
        }

        if (!$this->userCanPost($userId, (int)$data['channel_id'])) {
            return $this->error('Access denied for this channel', 403);
        }

        $postService = $this->container->make(PostService::class);

        try {
            $scheduleTime = strtotime($data['schedule_time']);
            
            if ($scheduleTime < time()) {
                return $this->error('Schedule time must be in the future', 400);
            }

            $scheduledId = $postService->createScheduledPost(
                $data['channel_id'],
                $userId,
                $scheduleTime,
                ['content_type' => 'text', 'content' => $data['content']]
            );

            return $this->success(['scheduled_id' => $scheduledId]);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    /**
     * Load the configured API keys.
     *
     * Keys are read from the API_KEYS env value as a comma-separated list of
     * "key:user_id" pairs, e.g. API_KEYS="abc...:12345,def...:67890".
     * No configuration means the API is disabled (fails closed).
     *
     * @return array<string,int>
     */
    private function loadApiKeys(): array
    {
        $config = $this->container->make(Config::class);
        $raw = (string) $config->get('API_KEYS', '');

        $keys = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $pair) {
            $sep = strrpos($pair, ':');
            if ($sep === false) {
                continue;
            }
            $key = substr($pair, 0, $sep);
            $userId = (int) substr($pair, $sep + 1);
            if ($key !== '' && $userId > 0) {
                $keys[$key] = $userId;
            }
        }

        return $keys;
    }

    /**
     * Resolve an API key to its owning user id using a constant-time compare.
     * Returns null when the key is empty or unknown.
     */
    private function getUserFromApiKey(string $apiKey): ?int
    {
        if ($apiKey === '') {
            return null;
        }

        foreach ($this->apiKeys as $key => $userId) {
            if (hash_equals($key, $apiKey)) {
                return $userId;
            }
        }

        return null;
    }

    /**
     * Check whether a user may publish to a given channel.
     */
    private function userCanPost(int $userId, int $channelId): bool
    {
        $authService = $this->container->make(AuthorizationService::class);
        return $authService->userOwnsChannel($userId, $channelId)
            || $authService->userHasPermission($userId, $channelId, 'post.create');
    }

    /**
     * Success response
     */
    private function success($data): array
    {
        return [
            'success' => true,
            'data' => $data
        ];
    }

    /**
     * Error response
     */
    private function error(string $message, int $code): array
    {
        return [
            'success' => false,
            'error' => $message,
            'code' => $code
        ];
    }
}
