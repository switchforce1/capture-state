<?php

namespace App\Ai;

enum AiProvider: string
{
  case OpenAI = 'openai';
  case Claude = 'claude';
  case Grok = 'grok';
  case DeepSeek = 'deepseek';

  public function label(): string
  {
    return match ($this) {
      self::OpenAI => 'ChatGPT (OpenAI)',
      self::Claude => 'Claude (Anthropic)',
      self::Grok => 'Grok (xAI)',
      self::DeepSeek => 'DeepSeek',
    };
  }

  public function endpoint(): string
  {
    return match ($this) {
      self::OpenAI => 'https://api.openai.com/v1/chat/completions',
      self::Claude => 'https://api.anthropic.com/v1/messages',
      self::Grok => 'https://api.x.ai/v1/chat/completions',
      self::DeepSeek => 'https://api.deepseek.com/chat/completions',
    };
  }
}
