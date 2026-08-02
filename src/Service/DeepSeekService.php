<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Основной AI-движок: DeepSeek (OpenAI-совместимый API).
 * Промпты общие с GigaChat — собирает PromptBuilder.
 */
class DeepSeekService implements ComplimentGeneratorInterface
{
    private const API_URL = 'https://api.deepseek.com/chat/completions';

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        private PromptBuilder $promptBuilder,
        private string $apiKey,
        private string $model = 'deepseek-v4-flash',
        private float $temperature = 1.3,
        private int $maxTokens = 300
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->apiKey !== 'your_deepseek_api_key_here';
    }

    public function generateCompliment(ComplimentContext $context): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('DeepSeek API key не настроен. Укажите DEEPSEEK_API_KEY в .env файле.');
        }

        $this->logger->info('DeepSeek: generating compliment', [
            'name' => $context->name,
            'role' => $context->role->value,
            'previousCount' => count($context->previousCompliments),
            'hasProfile' => $context->profileNotes !== null,
            'style' => $context->styleInstruction !== null,
        ]);

        try {
            $response = $this->httpClient->request('POST', self::API_URL, [
                // Жёсткие лимиты: зависший DeepSeek без них держал бы
                // единственный scheduler-worker до 30с+ на каждой попытке
                'timeout' => 10,
                'max_duration' => 20,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $this->apiKey,
                ],
                'json' => [
                    'model' => $this->model,
                    // У v4 режим рассуждений включён по умолчанию, а reasoning
                    // делит бюджет с ответом: на нашем промпте (персона + анти-клише
                    // + профиль + 10 сообщений дедупа) он съедал все 300 токенов и
                    // content приходил пустым. Плюс в режиме рассуждений
                    // игнорируется temperature — то есть креативность 1.3 не работала
                    'thinking' => ['type' => 'disabled'],
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $this->promptBuilder->buildSystemPrompt($context),
                        ],
                        [
                            'role' => 'user',
                            'content' => $this->promptBuilder->buildUserPrompt($context),
                        ],
                    ],
                    'temperature' => $this->temperature,
                    'max_tokens' => $this->maxTokens,
                ],
            ]);

            $data = $response->toArray();

            if (isset($data['choices'][0]['message']['content'])) {
                $compliment = trim($data['choices'][0]['message']['content']);
                $finishReason = $data['choices'][0]['finish_reason'] ?? null;

                if ($compliment === '') {
                    // finish_reason здесь — вся диагностика: 'length' означает, что
                    // ответ не поместился в max_tokens (см. режим рассуждений выше).
                    // Без него алерт «пустой ответ» не говорит ничего
                    $reasoningTokens = $data['usage']['completion_tokens_details']['reasoning_tokens'] ?? null;
                    throw new \RuntimeException(sprintf(
                        'DeepSeek API вернул пустой ответ (finish_reason: %s, токенов на рассуждения: %s)',
                        $finishReason ?? '—',
                        $reasoningTokens ?? '—'
                    ));
                }

                if ($finishReason === 'content_filter' || CensorRefusal::looksLike($compliment)) {
                    $this->logger->warning('DeepSeek: refusal instead of compliment', [
                        'finish_reason' => $finishReason,
                        'content' => mb_substr($compliment, 0, 200),
                    ]);
                    throw new \RuntimeException('DeepSeek вернул отказ вместо текста (finish_reason: ' . ($finishReason ?? '—') . ')');
                }

                $this->logger->info('DeepSeek: compliment generated successfully');
                return $compliment;
            }

            $this->logger->error('DeepSeek: unexpected response format', ['response' => $data]);
            throw new \RuntimeException('DeepSeek API вернул неожиданный ответ: ' . json_encode($data));
        } catch (\Symfony\Component\HttpClient\Exception\ClientException $e) {
            $responseBody = $e->getResponse()->getContent(false);
            $this->logger->error('DeepSeek: client error', [
                'statusCode' => $e->getResponse()->getStatusCode(),
                'body' => $responseBody,
            ]);
            throw new \RuntimeException('DeepSeek API ошибка (' . $e->getResponse()->getStatusCode() . '): ' . $responseBody);
        } catch (\Symfony\Component\HttpClient\Exception\ServerException $e) {
            $responseBody = $e->getResponse()->getContent(false);
            $this->logger->error('DeepSeek: server error', [
                'statusCode' => $e->getResponse()->getStatusCode(),
                'body' => $responseBody,
            ]);
            throw new \RuntimeException('DeepSeek API серверная ошибка (' . $e->getResponse()->getStatusCode() . '): ' . $responseBody);
        } catch (\Symfony\Component\HttpClient\Exception\TransportException $e) {
            $this->logger->error('DeepSeek: transport error', ['error' => $e->getMessage()]);
            throw new \RuntimeException('DeepSeek API ошибка соединения: ' . $e->getMessage());
        }
    }
}
