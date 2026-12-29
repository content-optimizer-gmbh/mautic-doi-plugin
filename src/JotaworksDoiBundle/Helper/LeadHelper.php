<?php

namespace MauticPlugin\JotaworksDoiBundle\Helper;
use Mautic\LeadBundle\Helper\CustomFieldHelper;

class LeadHelper {

    /**
     * Platzhalter, die dieser Helper selbst aufloest. Sie duerfen NICHT ueber den
     * generischen "Token = Alias eines Kontaktfeldes"-Zweig laufen, auch wenn ein
     * gleichnamiges Kontaktfeld existiert (doi_ip und doi_timestamp sind genau
     * solche Felder).
     */
    private const SPECIAL_TOKENS = ['doi_ip', 'doi_timestamp', 'tokenid', 'uuid'];

    /** Purpose prefix, so the hash is worthless for anything else that is signed with the same secret. */
    private const UUID_PURPOSE = 'jw-doi-uuid|';

    /**
     * Formats a point in time (default: now) in the timezone Mautic DISPLAYS dates in.
     *
     * $at is set by the delayed confirmation (link scanner protection): {doi_timestamp} must be
     * the time of the human click, not the time the Messenger worker applies the actions.
     *
     * Jetzt-Zeitpunkt in der Zeitzone, in der Mautic Datumsangaben ANZEIGT.
     *
     * doi_timestamp ist ein Textfeld: Mautic gibt es unveraendert aus, statt es wie ein
     * echtes Datumsfeld aus UTC in die Anzeigezeitzone umzurechnen. PHP laeuft auf diesen
     * Servern auf UTC (date.timezone=UTC), Mautic zeigt aber in default_timezone an
     * (Europe/Berlin). Mit einem blossen date() stand im Kontakt deshalb ein Zeitstempel,
     * der zwei Stunden vor allen anderen Datumsangaben desselben Kontakts lag.
     *
     * Die Zeitzone kommt aus Mautics eigener Konfiguration - auf demselben Weg wie in
     * CoreBundle/Helper/DateTimeHelper::setDefaultTimezone(). Damit bleibt der Helper
     * instanzunabhaengig und funktioniert auch dort, wo eine andere Zone eingestellt ist.
     *
     * ACHTUNG - Gegenstelle: Der geschriebene Wert wird vom Syncer gelesen
     * (maubot, MauticNewContactsForwardTask) und ins CRM uebertragen. Dieser parst ihn
     * ausdruecklich in dieser Zone und rechnet vor dem Versand nach UTC zurueck, damit im
     * CRM derselbe Zeitpunkt ankommt wie zuvor. Wird das Format oder die Zone hier
     * geaendert, muss die Gegenseite mitgeaendert werden.
     */
    private static function timeInDisplayTimezone(?\DateTimeInterface $at = null): string
    {
        static $timezone = null;

        if (null === $timezone) {
            $timezone = date_default_timezone_get();

            try {
                $loader     = new \Mautic\CoreBundle\Loader\ParameterLoader();
                $configured = $loader->getParameterBag()->get('default_timezone');
                if (!empty($configured)) {
                    $timezone = $configured;
                }
            } catch (\Throwable $e) {
                // Konfiguration nicht lesbar - bei der PHP-Vorgabe bleiben.
            }
        }

        $zone = new \DateTimeZone($timezone);
        $time = null === $at
            ? new \DateTimeImmutable('now', $zone)
            : \DateTimeImmutable::createFromInterface($at)->setTimezone($zone);

        return $time->format('d.m.Y H:i:s');
    }

    /**
     * 2.11.0: key for personal links such as preference pages ({uuid}). It depends only on the address and Mautic's
     * secret_key, so a later confirmation or a merge writes the same value and links in older emails keep working
     * ({tokenid} is random and changes with every confirmation).
     *
     * @return string 40 hex characters, '' without address or secret
     */
    public static function uuidForEmail(string $email, ?string $secret = null): string
    {
        $email  = mb_strtolower(trim($email));
        $secret ??= (string) (new \Mautic\CoreBundle\Loader\ParameterLoader())->getParameterBag()->get('secret_key', '');
        if ('' === $email || '' === $secret) {
            return '';
        }

        return substr(hash_hmac('sha256', self::UUID_PURPOSE.$email, $secret), 0, 40);
    }

    /**
     * @param \DateTimeInterface|null $confirmedAt time written for {doi_timestamp}; null = now
     *
     * @return list<string> aliases skipped because their value kept an unresolved placeholder: a token like
     *                      {email_validate} without a contact field of that alias must not be written as text
     *                      (it overwrote the email address of the contact)
     */
    public static function leadFieldUpdate($leadFieldUpdate, $leadModel, $lead, $ip = null, ?\DateTimeInterface $confirmedAt = null ): array {

        $skipped = [];
        if(empty($leadFieldUpdate))
        {
            return $skipped;
        }

        //get lead field configs 
        $leadValueConfigs = explode(',',$leadFieldUpdate );   
        
        //get current lead fields and values
        $leadFields = $lead->getFields(true);

        $leadValues = [];
        $uuidAliases = [];
        foreach($leadValueConfigs as $leadValueConfig)
        {
            list($leadFieldAlias, $leadFieldValue) = array_merge( explode( '=', $leadValueConfig ), array( true ) );
            // "a=1, b=2": the space after the comma is not part of the alias
            $leadFieldAlias = trim($leadFieldAlias);
            $leadFieldValue = is_string($leadFieldValue) ? trim($leadFieldValue) : $leadFieldValue;

            // we replace tokens if any
            if($leadFieldAlias && $leadFieldValue)
            {
                if ('{uuid}' === $leadFieldValue) {
                    $uuidAliases[] = $leadFieldAlias;
                    continue;
                }

                $timestring = self::timeInDisplayTimezone($confirmedAt);

                //generate token
                $token = bin2hex(openssl_random_pseudo_bytes(16));

                // Ist der Wert einer unserer eigenen Platzhalter? Dann NICHT als
                // Kontaktfeld-Alias interpretieren.
                $isSpecialToken = (bool) preg_match(
                    '/\{(' . implode('|', self::SPECIAL_TOKENS) . ')\}/',
                    $leadFieldValue
                );

                //if $leadFieldValue is token then replace with current lead field value
                if( !$isSpecialToken && preg_match('/\{.*\}/', $leadFieldValue) )
                {
                    $tokenAlias = str_replace(['{','}'],'',$leadFieldValue);
                    if(isset($leadFields[ $tokenAlias ])) {
                        // Mautic 4 lieferte hier den Wert direkt, ab Mautic 5 ein
                        // Array mit der Feldkonfiguration.
                        $leadFieldValue = is_array($leadFields[$tokenAlias])
                            ? ($leadFields[$tokenAlias]['normalizedValue'] ?? '')
                            : $leadFields[$tokenAlias];
                    }
                }

                $leadFieldValue = str_replace('{doi_ip}', (string) $ip, $leadFieldValue);
                $leadFieldValue = str_replace('{doi_timestamp}', $timestring, $leadFieldValue);
                $leadFieldValue = str_replace('{tokenid}', $token, $leadFieldValue);

                if (is_string($leadFieldValue) && preg_match('/\{[A-Za-z0-9_]+\}/', $leadFieldValue)) {
                    $skipped[] = $leadFieldAlias;
                    continue;
                }

                $leadValues[$leadFieldAlias] = $leadFieldValue;
            }

        }

        // 2.11.0: after the loop, because the same update usually writes the confirmed address (email={email_validate})
        foreach ($uuidAliases as $alias) {
            $uuid = self::uuidForEmail((string) ($leadValues['email'] ?? $lead->getEmail()));
            if ('' === $uuid) {
                $skipped[] = $alias;
                continue;
            }
            $leadValues[$alias] = $uuid;
        }

        if(!empty($leadValues) && !empty($leadFields)){
            $leadModel->setFieldValues($lead, CustomFieldHelper::fieldsValuesTransformer($leadFields, $leadValues), false);
            $leadModel->saveEntity($lead); 
        }

        return $skipped;
    }

}
