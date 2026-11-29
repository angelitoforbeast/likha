<?php

namespace App\Services\Chatbot;

/** Spec 325: the preview went over its time budget (MissedReplies::PREVIEW_SECONDS); the screen asks for a smaller window. */
class MissedRepliesTooSlow extends \RuntimeException
{
}
