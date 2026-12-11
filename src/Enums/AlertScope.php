<?php

namespace Statikbe\FilamentVoight\Enums;

/**
 * What an alert setting watches. Internal: the scope follows from where the
 * setting is managed, so it is never shown or chosen in the UI.
 */
enum AlertScope: string
{
    /** Audit run summaries and digests, for one project or (without a project) all of them. */
    case Project = 'project';

    /** One message per vulnerability Voight sees for the first time, across all projects. */
    case Vulnerability = 'vulnerability';
}
