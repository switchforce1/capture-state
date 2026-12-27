<?php

namespace App\Ai;

enum AiProvider: string
{
  case OpenAI = 'openai';
  case Claude = 'claude';
  case Grok = 'grok';
  case DeepSeek = 'deepseek';
  case Gemini = 'gemini';

  public function label(): string
  {
    return match ($this) {
      self::OpenAI => 'ChatGPT (OpenAI)',
      self::Claude => 'Claude (Anthropic)',
      self::Grok => 'Grok (xAI)',
      self::DeepSeek => 'DeepSeek',
      self::Gemini => 'Gemini (Google)',
    };
  }

  public function endpoint(): string
  {
    return match ($this) {
      self::OpenAI => 'https://api.openai.com/v1/chat/completions',
      self::Claude => 'https://api.anthropic.com/v1/messages',
      self::Grok => 'https://api.x.ai/v1/chat/completions',
      self::DeepSeek => 'https://api.deepseek.com/chat/completions',
      // Gemini's OpenAI-compatible endpoint: same request and answer as the chat completions above.
      self::Gemini => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
    };
  }

  /**
   * Models worth suggesting for a connector, any other one can be typed: identifiers read on 27 December 2026 in
   * each provider's own model list, current, open to every account and answering at endpoint(). Check there before
   * changing them.
   *
   * @return array<string, 'powerful'|'balanced'|'fast'|'economical'> what each one is for (ai.model_role.*)
   */
  public function suggestedModels(): array
  {
    return match ($this) {
      // https://developers.openai.com/api/docs/models
      self::OpenAI => ['gpt-6.3-astra' => 'powerful', 'gpt-6.2-sol' => 'balanced', 'gpt-6.1-terra' => 'fast', 'gpt-6-luna' => 'economical'],
      // https://platform.claude.com/docs/en/models/overview
      self::Claude => ['claude-fable-5-2' => 'powerful', 'claude-opus-5-6' => 'balanced', 'claude-sonnet-5-6' => 'fast', 'claude-haiku-5-5' => 'economical'],
      // https://docs.x.ai/developers/models
      self::Grok => ['grok-4.7' => 'powerful', 'grok-4.3' => 'economical'],
      // https://api-docs.deepseek.com/quick_start/pricing
      self::DeepSeek => ['deepseek-v4-pro' => 'powerful', 'deepseek-flash' => 'economical'],
      // https://ai.google.dev/gemini-api/docs/models
      self::Gemini => ['gemini-4-carbon' => 'powerful', 'gemini-4-neon' => 'balanced', 'gemini-helium' => 'fast', 'gemini-3.5-flash-lite' => 'economical'],
    };
  }
}
