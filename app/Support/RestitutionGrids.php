<?php

namespace App\Support;

class RestitutionGrids
{
    public const SCALE = 4;

    /**
     * @return list<string>
     */
    public static function consultantLabels(): array
    {
        return [
            'Diagnostic : concepts du cours, causes, chiffres du brief',
            'Critères des options : explicites, pondérés, justifiés',
            'Recommandation : claire, chiffrée, dans l\'enveloppe, échéances tenues',
            'Objection anticipée, et réponse préparée',
            'Défense en séance : écoute, fond, amendements explicites',
            'Présentation : structure, temps tenu, tous les membres parlent',
        ];
    }

    /**
     * @return list<string>
     */
    public static function directionLabels(): array
    {
        return [
            'Entrée dans le rôle : personas, intérêts, première personne',
            'Pertinence des challenges : questions liées au persona et au brief',
            'Hypothèses fragiles : un chiffre, un coût, un délai ou un risque',
            'Écoute : rebond sur les réponses, pas seulement les questions préparées',
            'Décision motivée : claire, argumentée, conditions explicites',
            'Parole : chaque persona s\'exprime',
        ];
    }
}
