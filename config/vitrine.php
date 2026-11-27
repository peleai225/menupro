<?php

/*
|--------------------------------------------------------------------------
| Site vitrine — contenus éditoriaux
|--------------------------------------------------------------------------
|
| Témoignages : n'ajouter QUE de vrais témoignages, avec l'accord écrit du commerçant.
| Tant que la liste est vide, la section « Ils utilisent MenuPro » est masquée.
|
| Format d'un témoignage :
|   [
|       'name'  => 'Prénom Nom',              // obligatoire
|       'role'  => 'Gérante, Maquis …',       // obligatoire
|       'city'  => 'Daloa',                   // facultatif
|       'text'  => 'Ce que la personne dit…', // obligatoire, sans chiffre invérifiable
|       'photo' => 'images/temoignages/x.webp', // facultatif, chemin dans public/ (WebP ≤ 40 Ko)
|   ],
|
*/

return [

    /*
    | Les trois offres de commerce mises en avant (accueil, inscription).
    | `register_type` = valeur de ?type= sur /inscription ; `restaurant_type` = valeur envoyée
    | par défaut dans le champ restaurant_type ; `from_plan` = plan dont le prix sert de « dès … ».
    */
    'offers' => [
        'restaurant' => [
            'label'           => 'Restaurant / Maquis',
            'register_type'   => null,
            'restaurant_type' => '',
            'from_plan'       => 'essentiel',
            'from_weekly'     => false,
        ],
        'stand' => [
            'label'           => 'Stand de rue',
            'register_type'   => 'stand',
            'restaurant_type' => 'stand',
            'from_plan'       => 'stand',
            'from_weekly'     => true,
        ],
        'boutique' => [
            'label'           => 'Boutique',
            'register_type'   => 'boutique',
            'restaurant_type' => 'boutique',
            'from_plan'       => 'stand',
            'from_weekly'     => false,
        ],
    ],

    'testimonials' => [
        // Aucun témoignage vérifié pour l'instant.
    ],

    /*
    | Villes proposées dans l'app client (app.menupro.ci). L'app n'affiche que celles où au
    | moins un livreur validé et actif est inscrit (GET /api/v1/restaurants/cities) : l'app
    | ne fait que de la livraison, une ville sans livreur ne servirait qu'à des commandes
    | impossibles à livrer.
    */
    'app_cities' => [
        'Abidjan', 'Daloa', 'Bouaké', 'Yamoussoukro', 'San-Pédro',
        'Man', 'Korhogo', 'Gagnoa', 'Divo', 'Abengourou',
    ],

    /*
    | Commerces de test : jamais montrés au public (sitemap, « Déjà en ligne », app.menupro.ci).
    | Les commerces is_demo et ceux sans aucun plat actif sont aussi masqués (Restaurant::scopeShowcasable).
    | Ajout sans déploiement de code : HIDDEN_RESTAURANT_SLUGS=slug1,slug2
    */
    'hidden_restaurant_slugs' => array_values(array_filter(array_map('trim', array_merge(
        ['pelefood'],
        explode(',', (string) env('HIDDEN_RESTAURANT_SLUGS', ''))
    )))),

];
