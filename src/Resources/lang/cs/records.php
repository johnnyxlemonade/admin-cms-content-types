<?php

declare(strict_types=1);

/*
 * This file is part of the Lemonade Framework.
 *
 * (c) Jan Mudrak <honzamudrak@gmail.com>
 *
 * This source file is licensed under the Apache License, Version 2.0.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

return [
    'relations' => ['move_earlier' => 'Posunout výše', 'move_later' => 'Posunout níže'],
    'repeater' => [
        'add' => 'Přidat položku',
        'remove' => 'Odebrat položku',
        'move' => 'Přetažením změnit pořadí položky',
        'empty' => 'Zatím tu nejsou žádné položky.',
    ],
    'module' => [
        'name' => 'Obsahové záznamy',
        'description' => 'Správa obsahových záznamů a jejich publikace.',
    ],

    'actions' => [
        'create' => 'Přidat záznam',
        'confirm_create' => 'Vytvořit',
        'edit' => 'Upravit',
        'delete' => 'Smazat',
        'restore' => 'Obnovit',
        'assign_owner' => 'Změnit vlastníka',
        'assign_owner_submit' => 'Změnit vlastníka',
        'owner_assigned' => 'Vlastník záznamu byl změněn',
        'deleted' => 'Záznam byl smazán',
        'restored' => 'Záznam byl obnoven jako koncept',
    ],

    'fields' => [
        'empty_value' => 'Nezadáno',
        'title' => 'Titulek záznamu',
        'title_help' => 'Název zobrazovaný ve výpisu a detailu záznamu.',
        'author_name' => 'Autor',
        'author_name_help' => 'Jméno autora, které lze zobrazit u publikovaného záznamu.',
        'tags' => 'Štítky',
        'tags_help' => 'Slouží k označení a filtrování záznamů. Vyberte existující štítek nebo zadejte nový.',
        'thumbnail' => 'Hlavní obrázek',
        'recommended' => 'Doporučený záznam',
        'recommended_help' => 'Záznam se zobrazí mezi doporučenými.',
        'show_author' => 'Zobrazit autora',
        'show_author_help' => 'U záznamu se zobrazí jméno autora.',
        'sharing_enabled' => 'Povolit sdílení',
        'sharing_enabled_help' => 'U záznamu se zobrazí tlačítka pro sdílení.',
        'show_published_at' => 'Zobrazit datum publikace',
        'show_published_at_help' => 'Datum bude uvedeno v hlavičce záznamu.',
        'show_thumbnail' => 'Zobrazit hlavní obrázek',
        'show_thumbnail_help' => 'Hlavní obrázek se zobrazí u záznamu.',
        'show_reading_time' => 'Zobrazit dobu čtení',
        'show_reading_time_help' => 'Automaticky vypočítaná orientační doba čtení.',
        'show_tags' => 'Zobrazit štítky',
        'show_tags_help' => 'Zobrazí štítky vybrané jazykové verze.',
        'publication_state' => 'Stav publikace',
        'published_at' => 'Datum publikace',
        'created_by' => 'Vytvořil',
        'created_at' => 'Vytvořeno',
        'updated_by' => 'Upravil',
        'updated_at' => 'Upraveno',
        'deleted_by' => 'Smazal',
        'deleted_at' => 'Smazáno',
        'owner' => 'Vlastník',
    ],

    'list' => [
        'title' => 'Obsahové záznamy',
        'description' => 'Publikované záznamy a koncepty',
        'search' => 'Hledat v záznamech…',
        'loading' => 'Načítání záznamů…',
        'empty' => 'Zatím žádné záznamy',
        'active' => 'Přehled',
        'deleted' => 'Smazané',
        'untitled_locale' => 'Bez názvu ({locale})',
    ],

    'filters' => [
        'all_values' => 'Všechny hodnoty',
        'state' => 'Stav publikace',
        'all_states' => 'Všechny stavy publikace',
        'locale' => 'Jazyk',
        'all_locales' => 'Všechny jazyky',
    ],

    'editor' => [
        'required_for_publication' => 'Pole označená * jsou povinná pro publikaci. Koncept můžete uložit i bez jejich vyplnění.',
        'title' => 'Upravit záznam',
        'create_title' => 'Nový záznam',
        'content' => 'Obsah',
        'publication' => 'Publikace',
        'ownership' => 'Autorství a vlastnictví',
        'locale' => [
            'label' => 'Jazykové verze',
            'existing_translation' => 'Překlad je k dispozici',
            'new_translation' => 'Překlad chybí',
            'disabled' => 'Jazyk není aktivní',
        ],
        'tabs' => [
            'content' => 'Obsah',
            'settings' => 'Nastavení',
        ],
        'sections' => [
            'localized_content' => 'Obsah',
            'localized_content_help' => 'Základní informace o záznamu',
            'recommendation' => 'Doporučení',
            'recommendation_help' => 'Zobrazení mezi doporučenými záznamy',
            'display' => 'Nastavení zobrazení',
            'display_help' => 'Zobrazení záznamu',
            'gallery_help' => 'Obrázky v galerii',
            'attachments_help' => 'Soubory ke stažení',
            'publication_help' => 'Stav a datum publikace',
            'ownership_help' => 'Historie změn a vlastník',
            'thumbnail_help' => 'Obrázek v přehledu a při sdílení',
        ],
        'not_implemented' => 'Zatím není k dispozici',
        'thumbnail' => [
            'title' => 'Hlavní obrázek',
            'help' => 'Obrázek se použije jako hlavní náhled záznamu.',
        ],
        'created' => 'Záznam byl vytvořen',
        'updated' => 'Záznam byl uložen',
    ],

    'validation' => [
        'type_disabled' => 'Tento obsahový typ je neaktivní. Nové záznamy nelze vytvořit.',
        'translation_required' => 'Zadejte titulek alespoň v jednom jazyce',
        'locale_required' => 'Vyberte jazyk',
        'title_required' => 'Zadejte titulek',
        'title_max_length' => 'Titulek může mít nejvýše 255 znaků',
        'author_max_length' => 'Jméno autora může mít nejvýše 255 znaků',
        'page_title_max_length' => 'Titulek stránky může mít nejvýše 180 znaků',
        'meta_description_max_length' => 'Popis pro vyhledávače může mít nejvýše 255 znaků',
        'keywords_max_length' => 'Klíčová slova mohou mít nejvýše 180 znaků',
        'tag_max_length' => 'Štítek může mít nejvýše 255 znaků',
        'locale_invalid' => 'Vybraný jazyk není aktivní',
        'publication_invalid' => 'Vyberte platný stav publikace',
        'canonical_route_base_missing' => 'Pro publikování vyberte související záznam s aktivní veřejnou URL v tomto jazyce.',
        'canonical_route_base_invalid' => 'Veřejnou URL nelze vytvořit, protože výsledná cesta je neplatná nebo příliš dlouhá.',
        'owner_invalid' => 'Vybraný vlastník neexistuje nebo byl smazán',
        'not_found' => 'Záznam neexistuje',
        'save_failed' => 'Záznam se nepodařilo uložit',
    ],

    'confirm' => [
        'delete' => 'Opravdu chcete tento záznam smazat?',
        'restore' => 'Opravdu chcete tento záznam obnovit jako koncept?',
    ],

    'audit' => [
        'events' => [
            'created' => 'Vytvořen záznam',
            'updated' => 'Upraven záznam',
            'translation_created' => 'Přidána jazyková verze záznamu',
            'translation_updated' => 'Upravena jazyková verze záznamu',
            'published' => 'Publikován záznam',
            'unpublished' => 'Záznam převeden na koncept',
            'deleted' => 'Smazán záznam',
            'restored' => 'Obnoven záznam jako koncept',
            'owner_transferred' => 'Změněn vlastník záznamu',
        ],
    ],

    'permissions' => [
        'view' => 'Zobrazit záznamy',
        'view_own' => 'Zobrazit vlastní záznamy',
        'create' => 'Vytvářet záznamy',
        'edit' => 'Upravovat záznamy',
        'edit_own' => 'Upravovat vlastní záznamy',
        'publish' => 'Publikovat záznamy',
        'publish_own' => 'Publikovat vlastní záznamy',
        'delete' => 'Mazat záznamy',
        'delete_own' => 'Mazat vlastní záznamy',
        'restore' => 'Obnovovat záznamy',
        'restore_own' => 'Obnovovat vlastní záznamy',
        'assign_owner' => 'Měnit vlastníka záznamů',
    ],
];
