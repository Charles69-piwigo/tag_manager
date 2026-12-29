<?php
/**
 * Données fournies à l'interface d'administration (lecture seule) et réglages du plugin.
 */

if (!defined('PHPWG_ROOT_PATH')) die('Hacking attempt!');

include_once(dirname(__FILE__) . '/i18n.php');

include_once(dirname(__FILE__) . '/names.php');
include_once(dirname(__FILE__) . '/file_resolver.php');
include_once(dirname(__FILE__) . '/xmp_reader.php');

// ---------------------------------------------------------------------------------------------
// Tags réservés : les tags de visages / personnes sont gérés par face_tag_editor et digiKam
// ---------------------------------------------------------------------------------------------

/** Racines de hiérarchie réservées (réglage « reserved », « Personnes » par défaut). */
function tagmanager_reserved_roots()
{
  $c = tagmanager_settings_get();
  return $c['reserved'];
}

/**
 * Identifiants des tags enregistrés comme tags de visage par face_tag / face_tag_editor
 * (table facetag_person_tags, absente si ces plugins n'ont jamais servi), tels quels.
 */
function tagmanager_face_registry_ids()
{
  static $ids = null;
  if ($ids !== null)
  {
    return $ids;
  }
  global $prefixeTable;
  $ids = array();
  $t = $prefixeTable . 'facetag_person_tags';
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', $t)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    $ids = array_map('intval', query2array('SELECT tag_id FROM `' . $t . '` WHERE is_face_tag = 1;', null, 'tag_id'));
  }
  return $ids;
}

/**
 * Tags dont le nom est celui d'un cadre de visage dans au moins un fichier lu par l'indexation
 * (table tag_manager_faces, absente avant la première indexation de la version 1.7a.1) : tag_id => true.
 */
function tagmanager_face_seen_ids()
{
  static $ids = null;
  if ($ids !== null)
  {
    return $ids;
  }
  $ids = array();
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FACES_TABLE)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    foreach (query2array('SELECT tag_id FROM `' . TAGMANAGER_FACES_TABLE . '`;', null, 'tag_id') as $id)
    {
      $ids[(int)$id] = true;
    }
  }
  return $ids;
}

/**
 * Racines de hiérarchie sous lesquelles les fichiers rangent les noms qui ont un cadre de visage
 * (d'après l'index) : racine => nombre de tags, du plus fréquent au moins fréquent. Sert à l'écran
 * Paramètres pour proposer la bonne racine (« Personnes », « People »…) et avertir si le réglage n'en
 * contient aucune.
 */
function tagmanager_face_roots()
{
  $seen = tagmanager_face_seen_ids();
  if (empty($seen))
  {
    return array();
  }
  $out = array();
  foreach (query2array('
SELECT path FROM ' . TAGMANAGER_PATHS_TABLE . '
  WHERE kind = \'tag\' AND status = \'ok\' AND tag_id IN (' . implode(',', array_keys($seen)) . ')
;', null, 'path') as $p)
  {
    $segs = explode('|', $p);
    if (count($segs) < 2)
    {
      continue; // tag à plat : pas de racine
    }
    $out[$segs[0]] = isset($out[$segs[0]]) ? $out[$segs[0]] + 1 : 1;
  }
  arsort($out);
  return $out;
}

/**
 * Tags inscrits comme visages dans le registre de face_tag mais que les fichiers rangent sous une racine
 * normale (chemin indexé « ok » hors racines réservées) : tag_id => chemin.
 * Cas réel : un cadre de visage « Arak » dessiné sur un chien puis supprimé ; face_tag / face_tag_editor
 * inscrivent un nom dans le registre mais ne l'en retirent jamais. Les fichiers font foi.
 * Un tag du registre « à plat » (sans chemin) reste réservé : rien ne prouve que ce n'est pas une personne.
 */
function tagmanager_face_registry_overridden()
{
  static $over = null;
  if ($over !== null)
  {
    return $over;
  }
  $over = array();
  $ids = tagmanager_face_registry_ids();
  if (empty($ids))
  {
    return $over;
  }
  $roots = tagmanager_reserved_roots();
  $seen = tagmanager_face_seen_ids();
  foreach (query2array('
SELECT tag_id, path FROM ' . TAGMANAGER_PATHS_TABLE . '
  WHERE kind = \'tag\' AND status = \'ok\' AND tag_id IN (' . implode(',', $ids) . ')
;') as $r)
  {
    if (isset($seen[(int)$r['tag_id']]))
    {
      continue; // un fichier lu a un cadre de visage à ce nom : c'est bien une personne, quelle que soit sa racine
    }
    $reserved = false;
    foreach ($roots as $root)
    {
      if ($r['path'] === $root || strpos($r['path'], $root . '|') === 0)
      {
        $reserved = true;
        break;
      }
    }
    if (!$reserved)
    {
      $over[(int)$r['tag_id']] = $r['path'];
    }
  }
  return $over;
}

/**
 * Tags de visage effectifs (cachés et protégés) :
 *  - registre de face_tag, moins les tags que les fichiers rangent ailleurs (tagmanager_face_registry_overridden) ;
 *  - plus les noms vus en cadre de visage dans un fichier (sert aussi sans face_tag), SAUF :
 *    les homonymes connus (table des homonymes : personne ET tag ordinaire, ex. « Pic »), et ceux dont le chemin
 *    indexé est un chemin ordinaire (hors racines réservées) : personne sous une racine non réservée (People|…)
 *    ou homonyme non encore repéré ; ils restent visibles et sont signalés dans « À réconcilier »
 *    (tagmanager_face_unrooted_ids()).
 */
function tagmanager_face_tag_ids()
{
  static $ids = null;
  if ($ids !== null)
  {
    return $ids;
  }
  $over = tagmanager_face_registry_overridden();
  $set = array();
  foreach (tagmanager_face_registry_ids() as $id)
  {
    if (!isset($over[$id]))
    {
      $set[$id] = true;
    }
  }
  $unrooted = tagmanager_face_unrooted_ids();
  $homonyms = tagmanager_homonym_ids();
  foreach (tagmanager_face_seen_ids() as $id => $x)
  {
    if (!isset($set[$id]) && !isset($unrooted[$id]) && !isset($homonyms[$id]))
    {
      $set[$id] = true;
    }
  }
  $ids = array_keys($set);
  return $ids;
}

/** Tags enregistrés comme homonymes (personne et tag ordinaire) par l'indexation : tag_id => true. */
function tagmanager_homonym_ids()
{
  static $ids = null;
  if ($ids !== null)
  {
    return $ids;
  }
  $ids = array();
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_HOMONYMS_TABLE)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    foreach (query2array('SELECT tag_id FROM `' . TAGMANAGER_HOMONYMS_TABLE . '`;', null, 'tag_id') as $id)
    {
      $ids[(int)$id] = true;
    }
  }
  return $ids;
}

/**
 * Noms vus en cadre de visage, absents du registre de face_tag, dont le chemin indexé est ordinaire (hors
 * racines réservées) : tag_id => chemin. Personne rangée sous une racine non réservée, ou homonyme.
 */
function tagmanager_face_unrooted_ids()
{
  static $out = null;
  if ($out !== null)
  {
    return $out;
  }
  $out = array();
  $seen = tagmanager_face_seen_ids();
  if (empty($seen))
  {
    return $out;
  }
  $registry = array_flip(tagmanager_face_registry_ids());
  $roots = tagmanager_reserved_roots();
  foreach (query2array('
SELECT tag_id, path FROM ' . TAGMANAGER_PATHS_TABLE . '
  WHERE kind = \'tag\' AND status = \'ok\' AND tag_id IN (' . implode(',', array_keys($seen)) . ')
;') as $r)
  {
    if (isset($registry[(int)$r['tag_id']]))
    {
      continue; // registre ET cadre : c'est une personne (voir tagmanager_face_registry_overridden)
    }
    $reserved = false;
    foreach ($roots as $root)
    {
      if ($r['path'] === $root || strpos($r['path'], $root . '|') === 0) { $reserved = true; break; }
    }
    if (!$reserved)
    {
      $out[(int)$r['tag_id']] = $r['path'];
    }
  }
  return $out;
}

/**
 * Identifiants des tags que face_tag / face_tag_editor ont enregistrés puis qui ont été
 * déverrouillés (is_face_tag = 0) : ce sont les candidats aux homonymes personne / tag normal.
 */
function tagmanager_face_registry_unflagged_ids()
{
  global $prefixeTable;
  $t = $prefixeTable . 'facetag_person_tags';
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\_', $t)) . '\';');
  if (pwg_db_num_rows($r) === 0)
  {
    return array();
  }
  return array_map('intval', query2array('SELECT tag_id FROM `' . $t . '` WHERE is_face_tag = 0;', null, 'tag_id'));
}

/** Vrai si le tag relève des visages / personnes (donc pas de ce plugin). */
function tagmanager_is_reserved($tag_id, $name, $path)
{
  if ($tag_id !== null && in_array((int)$tag_id, tagmanager_face_tag_ids(), true))
  {
    return true;
  }
  foreach (tagmanager_reserved_roots() as $root)
  {
    if ($name === $root)
    {
      return true; // le nom du groupe lui-même, utilisé comme tag à plat
    }
    if ($path !== null && $path !== '' && ($path === $root || strpos($path, $root . '|') === 0))
    {
      return true;
    }
  }
  return false;
}

/** Fragment SQL « n'est pas un tag réservé » (sans AND initial), pour la table des chemins. */
function tagmanager_sql_not_reserved($path_col, $tag_col)
{
  $w = array('1 = 1');
  foreach (tagmanager_reserved_roots() as $root)
  {
    $like = pwg_db_real_escape_string(str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $root));
    $eq = pwg_db_real_escape_string($root);
    $w[] = '(' . $path_col . ' IS NULL OR (' . $path_col . ' NOT LIKE \'' . $like . '|%\' AND ' . $path_col . ' <> \'' . $eq . '\'))';
  }
  $ids = tagmanager_face_tag_ids();
  if (!empty($ids))
  {
    $w[] = '(' . $tag_col . ' IS NULL OR ' . $tag_col . ' NOT IN (' . implode(',', $ids) . '))';
  }
  return implode(' AND ', $w);
}

/** Fragment SQL « le nom n'est pas celui d'une racine réservée » (pour les tags à plat). */
function tagmanager_sql_not_name($name_col)
{
  $roots = tagmanager_reserved_roots();
  if (empty($roots))
  {
    return '1 = 1';
  }
  $q = array();
  foreach ($roots as $r)
  {
    $q[] = '\'' . pwg_db_real_escape_string($r) . '\'';
  }
  return $name_col . ' NOT IN (' . implode(',', $q) . ')';
}

/** Fragment « AND t.id NOT IN (...) » pour exclure les tags de visage enregistrés (vide si aucun). */
function tagmanager_sql_not_face($tag_col)
{
  $ids = tagmanager_face_tag_ids();
  return empty($ids) ? '' : ' AND ' . $tag_col . ' NOT IN (' . implode(',', $ids) . ')';
}

// ---------------------------------------------------------------------------------------------
// Albums physiques et tags
// ---------------------------------------------------------------------------------------------

/**
 * Condition SQL « photo visible par l'utilisateur courant » sur la table des images d'alias $alias,
 * selon les mécanismes de Piwigo (albums interdits, niveau de confidentialité, accès aux images).
 * Seulement les fichiers JPEG. Webmestres : aucune autre restriction. Les autres utilisateurs ne voient et ne modifient
 * que les photos qu'ils pourraient voir dans la galerie.
 */
function tagmanager_visible_sql($alias = 'i', $jpeg_only = true)
{
  global $user;
  // seuls les JPEG portent des métadonnées XMP/IPTC écrites par le moteur : PNG, vidéos, etc. sont exclus
  // pour tout le monde (ils se taguent par la méthode standard de Piwigo)
  $conds = $jpeg_only ? array('LOWER(' . $alias . '.path) REGEXP \'[.]jpe?g$\'') : array();
  if (is_webmaster())
  {
    return $jpeg_only ? $conds[0] : '';
  }
  if (!empty($user['forbidden_categories']))
  {
    $conds[] = 'EXISTS (SELECT 1 FROM ' . IMAGE_CATEGORY_TABLE . ' tmic WHERE tmic.image_id = ' . $alias . '.id AND tmic.category_id NOT IN (' . $user['forbidden_categories'] . '))';
  }
  else
  {
    $conds[] = 'EXISTS (SELECT 1 FROM ' . IMAGE_CATEGORY_TABLE . ' tmic WHERE tmic.image_id = ' . $alias . '.id)';
  }
  $lvl = get_sql_condition_FandF(array('forbidden_images' => $alias . '.id'), null, true);
  if ($lvl !== '' && $lvl !== null)
  {
    $conds[] = $lvl;
  }
  return '(' . implode(' AND ', $conds) . ')';
}

/**
 * Albums tels que la galerie les montre (« Gestion des albums ») : albums synchronisés depuis galleries et
 * albums créés dans Piwigo (où arrivent les photos envoyées par upload), dans l'ordre de l'arbre. Une photo
 * appartient à tous les albums auxquels elle est associée (image_category), quel que soit son fichier.
 * Photos sans aucun album (« orphelines ») : album fictif -1, webmestres seulement.
 */
define('TAGMANAGER_ORPHANS', -1);

/** Albums interdits à l'utilisateur courant (clés), aucun pour un webmestre. */
function tagmanager_forbidden_albums()
{
  global $user;
  if (is_webmaster() || empty($user['forbidden_categories']))
  {
    return array();
  }
  return array_flip(array_map('intval', explode(',', $user['forbidden_categories'])));
}

/**
 * Position de chaque album dans l'arbre de « Gestion des albums » (id => rang 0, 1, 2…).
 * global_rank est un texte (« 1.10 » avant « 1.2 » en SQL) : tri en PHP, segment par segment.
 */
function tagmanager_album_order()
{
  static $order = null;
  if ($order !== null)
  {
    return $order;
  }
  $rows = query2array('SELECT id, global_rank FROM ' . CATEGORIES_TABLE . ';');
  foreach ($rows as $k => $r)
  {
    $rows[$k]['r'] = ($r['global_rank'] === null || $r['global_rank'] === '') ? array(PHP_INT_MAX) : array_map('intval', explode('.', (string)$r['global_rank']));
  }
  usort($rows, function ($x, $y)
  {
    $rx = $x['r']; $ry = $y['r'];
    for ($k = 0; $k < min(count($rx), count($ry)); $k++)
    {
      if ($rx[$k] !== $ry[$k]) { return $rx[$k] < $ry[$k] ? -1 : 1; }
    }
    if (count($rx) !== count($ry)) { return count($rx) < count($ry) ? -1 : 1; }
    return (int)$x['id'] - (int)$y['id'];
  });
  $order = array();
  foreach ($rows as $k => $r)
  {
    $order[(int)$r['id']] = $k;
  }
  return $order;
}

/**
 * Albums SmartAlbums (contenu calculé d'après les tags) : id => 1, ou 2 s'il n'a plus aucun critère (seulement
 * les lignes « mode » / « limit ») : SmartAlbums construit alors une requête sans WHERE et y range presque toutes
 * les photos de la galerie (cas « 1979-1980 Maroc » sur photodev2). Vide si le plugin est absent.
 */
function tagmanager_smart_albums()
{
  global $prefixeTable;
  static $smart = null;
  if ($smart !== null)
  {
    return $smart;
  }
  $smart = array();
  $t = $prefixeTable . 'category_filters';
  if (!pwg_db_num_rows(pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string($t) . '\';')))
  {
    return $smart;
  }
  $res = pwg_query('SELECT category_id AS c, SUM(type NOT IN (\'mode\', \'limit\')) AS rules FROM ' . $t . ' GROUP BY category_id;');
  while ($r = pwg_db_fetch_assoc($res))
  {
    $smart[(int)$r['c']] = (int)$r['rules'] > 0 ? 1 : 2;
  }
  return $smart;
}

/**
 * Mise à jour d'un SmartAlbum depuis l'écran Étiqueter (icône ⟳) : SmartAlbums recalcule le contenu d'un album
 * d'après ses critères avec smart_make_associations() (le même appel que son bouton « Régénérer »).
 * Seules les associations « smart » changent ; les photos rangées à la main dans l'album restent.
 *  = false : aperçu sans écriture (smart_get_pictures() ne fait que lire).
 */
function tagmanager_smart_refresh($cat_id, $apply)
{
  $cat_id = (int)$cat_id;
  $smart = tagmanager_smart_albums();
  if (!function_exists('smart_make_associations') || !function_exists('smart_get_pictures') || !defined('CATEGORY_FILTERS_TABLE'))
  {
    return array('ok' => false, 'error' => tagmanager_t('Le plugin SmartAlbums n\'est pas actif.'));
  }
  $forb = tagmanager_forbidden_albums();
  if (!isset($smart[$cat_id]) || isset($forb[$cat_id]))
  {
    return array('ok' => false, 'error' => tagmanager_t('Cet album n\'est pas un SmartAlbum.'));
  }
  if ($smart[$cat_id] === 2)
  {
    return array('ok' => false, 'error' => tagmanager_t('Ce SmartAlbum n\'a aucun critère : sa mise à jour y rangerait presque toute la galerie. Corrigez d\'abord ses critères dans SmartAlbums.'));
  }
  @set_time_limit(120);
  // set_random_representant() (appelée par smart_make_associations) et invalidate_user_cache() sont des
  // fonctions de l'administration, absentes de la page publique (page.php)
  include_once(PHPWG_ROOT_PATH . 'admin/include/functions.php');

  // colonne ENUM('true','false') de SmartAlbums : comparer au texte (« smart = false » ne trouve aucune ligne)
  $before = array_map('intval', query2array('SELECT image_id FROM ' . IMAGE_CATEGORY_TABLE . ' WHERE category_id = ' . $cat_id . ' AND smart = \'true\';', null, 'image_id'));
  $manual = (int)pwg_db_fetch_row(pwg_query('SELECT COUNT(*) FROM ' . IMAGE_CATEGORY_TABLE . ' WHERE category_id = ' . $cat_id . ' AND smart <> \'true\';'))[0];
  $after = $apply ? smart_make_associations($cat_id) : smart_get_pictures($cat_id);
  $after = array_values(array_unique(array_map('intval', is_array($after) ? $after : array())));

  if ($apply)
  {
    // comme SmartAlbums après une régénération : vider le cache sans relancer le calcul de tous les SmartAlbums
    if (!defined('SMART_NOT_UPDATE'))
    {
      define('SMART_NOT_UPDATE', 1);
    }
    invalidate_user_cache();
  }

  $name = query2array('SELECT name FROM ' . CATEGORIES_TABLE . ' WHERE id = ' . $cat_id . ';', null, 'name');
  return array(
    'ok' => true,
    'applied' => (bool)$apply,
    'name' => $name ? strip_tags(trigger_change('render_category_name', $name[0], 'tag_manager')) : '',
    'before' => count($before),
    'after' => count($after),
    'added' => count(array_diff($after, $before)),
    'removed' => count(array_diff($before, $after)),
    'manual' => $manual,
  );
}

/**
 * Condition SQL « photo sans aucun album » sur la table des images d'alias $alias.
 */
function tagmanager_orphan_sql($alias = 'i')
{
  return 'NOT EXISTS (SELECT 1 FROM ' . IMAGE_CATEGORY_TABLE . ' tmo WHERE tmo.image_id = ' . $alias . '.id)';
}

/**
 * Condition SQL « photo portant au moins un des tags $in » (liste d'identifiants entiers déjà validés)
 * sur la table des images d'alias $alias.
 */
function tagmanager_tag_filter_sql($alias, $in)
{
  return 'EXISTS (SELECT 1 FROM ' . IMAGE_TAG_TABLE . ' tmt WHERE tmt.image_id = ' . $alias . '.id AND tmt.tag_id IN (' . $in . '))';
}

function tagmanager_data_albums()
{
  $vis = tagmanager_visible_sql('i');
  $forb = tagmanager_forbidden_albums();
  $smart = tagmanager_smart_albums();

  $rows = query2array('SELECT id, name, id_uppercat FROM ' . CATEGORIES_TABLE . ';', 'id');
  // photos visibles associées directement à chaque album (les sous-albums sont additionnés par le navigateur)
  $counts = query2array('
SELECT ic.category_id AS c, COUNT(DISTINCT i.id) AS n
  FROM ' . IMAGE_CATEGORY_TABLE . ' ic JOIN ' . IMAGES_TABLE . ' i ON i.id = ic.image_id
  WHERE ' . $vis . '
  GROUP BY ic.category_id
;', 'c', 'n');

  // tous les fichiers (vidéos, PNG… compris) : un album sans JPEG n'est pas forcément vide dans la galerie (lien ↗)
  $all_counts = query2array('
SELECT category_id AS c, COUNT(*) AS n
  FROM ' . IMAGE_CATEGORY_TABLE . '
  GROUP BY category_id
;', 'c', 'n');

  // SmartAlbum « inondé » : critères perdus ou ne désignant plus rien (ex. « pas dans l'album X » avec X
  // supprimé) -> il contient l'essentiel de la galerie
  $row = pwg_db_fetch_row(pwg_query('SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' i WHERE ' . $vis . ';'));
  $all = (int)$row[0];

  $out = array();
  foreach (tagmanager_album_order() as $id => $rank)
  {
    if (!isset($rows[$id]) || isset($forb[$id]))
    {
      continue;
    }
    $r = $rows[$id];
    $par = $r['id_uppercat'] === null ? null : (int)$r['id_uppercat'];
    $n = isset($counts[$id]) ? (int)$counts[$id] : 0;
    $a = array(
      'id' => $id,
      'name' => strip_tags(trigger_change('render_category_name', $r['name'], 'tag_manager')),
      'parent' => ($par !== null && !isset($forb[$par])) ? $par : null,
      'n' => $n,
      'na' => isset($all_counts[$id]) ? (int)$all_counts[$id] : 0,
      'smart' => isset($smart[$id]),
    );
    if (isset($smart[$id]) && ($smart[$id] === 2 || ($all > 100 && $n >= 0.8 * $all)))
    {
      $a['broken'] = $smart[$id] === 2 ? 'norule' : 'flood';
    }
    $out[] = $a;
  }

  // les orphelines ne sont visibles que des webmestres (la galerie ne les montre à personne d'autre)
  if (is_webmaster())
  {
    $row = pwg_db_fetch_row(pwg_query('SELECT COUNT(*) FROM ' . IMAGES_TABLE . ' i WHERE ' . tagmanager_orphan_sql('i') . ' AND ' . $vis . ';'));
    $out[] = array('id' => TAGMANAGER_ORPHANS, 'name' => tagmanager_t('Photos orphelines'), 'parent' => null, 'n' => (int)$row[0], 'smart' => false, 'orphans' => true);
  }
  return $out;
}

/**
 * Album de rattachement de chaque photo (bandeaux de la vue par tag, liste « Albums » de la fiche) :
 * son album de stockage s'il est visible (photo synchronisée), sinon le premier de ses albums dans l'ordre
 * de l'arbre, en passant les albums ordinaires avant les SmartAlbums, et un SmartAlbum sans critère en
 * dernier ; null = aucun album visible (orpheline).
 *
 * @return array id => array('id', 'alb', 'd')
 */
function tagmanager_home_albums($from, $where)
{
  $order = tagmanager_album_order();
  $smart = tagmanager_smart_albums();
  $big = count($order) + 1;
  foreach ($smart as $c => $kind)
  {
    if (isset($order[$c])) { $order[$c] += $kind * $big; }
  }
  $forb = tagmanager_forbidden_albums();
  $res = pwg_query('
SELECT i.id, i.storage_category_id AS s, i.date_creation AS d, ic.category_id AS c
  FROM ' . $from . ' LEFT JOIN ' . IMAGE_CATEGORY_TABLE . ' ic ON ic.image_id = i.id
  WHERE ' . $where . '
;');
  $out = array();
  $stored = array();
  while ($r = pwg_db_fetch_assoc($res))
  {
    $id = (int)$r['id'];
    if (!isset($out[$id]))
    {
      $out[$id] = array('id' => $id, 'alb' => null, 'd' => $r['d']);
    }
    if ($r['c'] === null || isset($stored[$id]))
    {
      continue;
    }
    $c = (int)$r['c'];
    if (isset($forb[$c]) || !isset($order[$c]))
    {
      continue;
    }
    if ($r['s'] !== null && (int)$r['s'] === $c)
    {
      $out[$id]['alb'] = $c;
      $stored[$id] = true;
    }
    elseif ($out[$id]['alb'] === null || $order[$c] < $order[$out[$id]['alb']])
    {
      $out[$id]['alb'] = $c;
    }
  }
  return $out;
}

/** Tags de Piwigo avec leur chemin indexé et le nombre de photos. */
function tagmanager_data_tags()
{
  $rows = query2array('
SELECT t.id, t.name, COUNT(i.id) AS n, COUNT(it.image_id) AS na, p.path, p.status
  FROM ' . TAGS_TABLE . ' t
    LEFT JOIN ' . IMAGE_TAG_TABLE . ' it ON it.tag_id = t.id
    LEFT JOIN ' . IMAGES_TABLE . ' i ON i.id = it.image_id' . (tagmanager_visible_sql('i') === '' ? '' : ' AND ' . tagmanager_visible_sql('i')) . '
    LEFT JOIN ' . TAGMANAGER_PATHS_TABLE . ' p ON p.tag_id = t.id AND p.kind = \'tag\'
  GROUP BY t.id, t.name, p.path, p.status
  ORDER BY t.name
;');

  $tags = array();
  foreach ($rows as $r)
  {
    if (tagmanager_is_reserved($r['id'], $r['name'], $r['path']))
    {
      continue; // tags de visage : gérés par face_tag_editor / digiKam
    }
    $tags[] = array(
      'id' => (int)$r['id'],
      'name' => $r['name'],
      'n' => (int)$r['n'],
      'na' => (int)$r['na'], // toutes les photos, visibles ou non : 0 = tag sans photo
      'path' => $r['path'],
      'status' => $r['status'],
    );
  }

  $groups = query2array('SELECT path FROM ' . TAGMANAGER_PATHS_TABLE . ' WHERE kind = \'group\';', null, 'path');

  return array('tags' => $tags, 'groups' => $groups);
}

/**
 * Tri des photos d'un album, le même que la page de l'album dans Piwigo (include/section_init.inc.php) : tri propre
 * à l'album (categories.image_order), sinon tri général. $single = album seul : le tri manuel (`rank`) est possible ;
 * avec les sous-niveaux ($id = album du haut) ou pour les orphelines, il est écarté.
 */
function tagmanager_album_photo_order($id, $single)
{
  global $conf;

  $order = '';
  if ($id > 0)
  {
    $row = pwg_db_fetch_row(pwg_query('SELECT image_order FROM ' . CATEGORIES_TABLE . ' WHERE id = ' . intval($id) . ';'));
    $order = $row ? trim((string)$row[0]) : '';
  }
  $general = $single ? $conf['order_by_inside_category'] : $conf['order_by'];
  foreach (array($order, $general) as $o)
  {
    $o = trim(preg_replace('/^\s*ORDER\s+BY\s+/i', '', (string)$o));
    if (!$single)
    {
      $o = trim(preg_replace('/(^|,)\s*`?\brank\b`?(\s+(ASC|DESC))?\s*(?=,|$)/i', '', $o), ', ');
    }
    if ($o !== '')
    {
      return 'ORDER BY ' . $o;
    }
  }
  return 'ORDER BY i.date_creation';
}

/**
 * Photos d'un album (avec ou sans sous-albums) ou d'un ensemble de tags, par pages.
 *
 * @param string $mode  album | tag
 * @param array  $ids   identifiants d'albums ou de tags
 */
function tagmanager_data_photos($mode, array $ids, $offset, $limit)
{
  include_once(PHPWG_ROOT_PATH . 'include/derivative.inc.php');

  $ids = array_values(array_filter(array_map('intval', $ids)));
  $offset = max(0, intval($offset));
  $limit = max(1, min(500, intval($limit)));
  if (empty($ids))
  {
    return array('total' => 0, 'photos' => array());
  }
  $in = implode(',', $ids);

  if ($mode === 'album')
  {
    $from = IMAGES_TABLE . ' i';
    // photos associées à l'album (image_category), qu'elles viennent de galleries ou d'un upload
    $forb = tagmanager_forbidden_albums();
    $real = array_values(array_filter($ids, function ($v) use ($forb) { return $v > 0 && !isset($forb[$v]); }));
    $conds = array();
    if ($real) { $conds[] = 'EXISTS (SELECT 1 FROM ' . IMAGE_CATEGORY_TABLE . ' tma WHERE tma.image_id = i.id AND tma.category_id IN (' . implode(',', $real) . '))'; }
    if (in_array(TAGMANAGER_ORPHANS, $ids, true) && is_webmaster()) { $conds[] = tagmanager_orphan_sql('i'); }
    if (!$conds) { return array('total' => 0, 'photos' => array()); }
    $where = '(' . implode(' OR ', $conds) . ')';
  }
  else
  {
    // EXISTS et non JOIN : une photo de N tags du groupe ne donne qu'une ligne (avec les sous-niveaux d'un grand
    // groupe, la jointure multipliait les lignes lues par tagmanager_home_albums et épuisait la mémoire de PHP)
    $from = IMAGES_TABLE . ' i';
    $where = tagmanager_tag_filter_sql('i', $in);
  }

  $vis = tagmanager_visible_sql('i');
  if ($vis !== '')
  {
    $where = '(' . $where . ') AND ' . $vis;
  }

  $row = pwg_db_fetch_row(pwg_query('SELECT COUNT(DISTINCT i.id) FROM ' . $from . ' WHERE ' . $where . ';'));
  $total = (int)$row[0];

  $home = array();
  if ($mode === 'album')
  {
    // un seul album : jointure avec image_category (une ligne par photo), nécessaire au tri manuel (`rank`)
    $single = (count($ids) === 1 && $ids[0] > 0);
    $join = $single ? ' INNER JOIN ' . IMAGE_CATEGORY_TABLE . ' tmr ON tmr.image_id = i.id AND tmr.category_id = ' . $ids[0] : '';
    $imgs = query2array('
SELECT i.*
  FROM ' . $from . $join . '
  WHERE ' . $where . '
  ' . tagmanager_album_photo_order($ids[0], $single) . ', i.id
  LIMIT ' . $offset . ', ' . $limit . '
;');
  }
  else
  {
    // Par tag : photos regroupées par album de rattachement, dans l'ordre de l'arbre des albums (bandeaux
    // d'album dans la grille) ; orphelines à la fin.
    $all = array_values(tagmanager_home_albums($from, $where));
    $order = tagmanager_album_order();
    usort($all, function ($x, $y) use ($order)
    {
      $rx = $x['alb'] !== null ? $order[$x['alb']] : PHP_INT_MAX;
      $ry = $y['alb'] !== null ? $order[$y['alb']] : PHP_INT_MAX;
      if ($rx !== $ry) { return $rx < $ry ? -1 : 1; }
      if ((string)$x['d'] !== (string)$y['d']) { return strcmp((string)$x['d'], (string)$y['d']); }
      return $x['id'] - $y['id'];
    });
    foreach ($all as $a) { $home[$a['id']] = $a['alb']; }
    $page_ids = array();
    foreach (array_slice($all, $offset, $limit) as $a) { $page_ids[] = (int)$a['id']; }
    $imgs = array();
    if (!empty($page_ids))
    {
      $byid = array();
      foreach (query2array('SELECT * FROM ' . IMAGES_TABLE . ' WHERE id IN (' . implode(',', $page_ids) . ');') as $i) { $byid[(int)$i['id']] = $i; }
      foreach ($page_ids as $id) { if (isset($byid[$id])) { $imgs[] = $byid[$id]; } }
    }
  }

  $ids_page = array();
  foreach ($imgs as $i)
  {
    $ids_page[] = (int)$i['id'];
  }

  $tags_of = array();
  if (!empty($ids_page))
  {
    $res = pwg_query('SELECT image_id, tag_id FROM ' . IMAGE_TAG_TABLE . ' WHERE image_id IN (' . implode(',', $ids_page) . ');');
    while ($r = pwg_db_fetch_assoc($res))
    {
      $tags_of[(int)$r['image_id']][] = (int)$r['tag_id'];
    }
  }

  $types = array('medium' => IMG_MEDIUM, 'large' => IMG_LARGE, 'xlarge' => IMG_XLARGE);
  $cfg = tagmanager_settings_get();
  $thumb_type = $types[$cfg['thumb']];

  $photos = array();
  foreach ($imgs as $i)
  {
    $id = (int)$i['id'];
    $photos[] = array(
      'id' => $id,
      'file' => $i['file'],
      'alb' => isset($home[$id]) ? $home[$id] : null,
      // Adresse en clair : elle peut contenir « &amp; » (action.php, petites photos), et app.js échappe déjà
      'thumb' => str_replace('&amp;', '&', DerivativeImage::url($thumb_type, $i)),
      'tags' => isset($tags_of[$id]) ? $tags_of[$id] : array(),
    );
  }

  return array('total' => $total, 'photos' => $photos);
}

/** Photos distinctes et albums concernés par un ensemble de tags. */
function tagmanager_data_tag_albums(array $tag_ids)
{
  $ids = array_values(array_filter(array_map('intval', $tag_ids)));
  if (empty($ids))
  {
    return array('total' => 0, 'albums' => array());
  }
  $in = implode(',', $ids);
  $vis = tagmanager_visible_sql('i');
  $visAnd = $vis === '' ? '' : ' AND ' . $vis;

  // chaque photo compte une fois, dans son album de rattachement (comme les bandeaux de la vue par tag)
  $home = tagmanager_home_albums(IMAGES_TABLE . ' i', tagmanager_tag_filter_sql('i', $in) . $visAnd);
  $count = array();
  foreach ($home as $h)
  {
    $k = $h['alb'] === null ? 0 : $h['alb'];
    $count[$k] = isset($count[$k]) ? $count[$k] + 1 : 1;
  }
  arsort($count);

  $out = array();
  foreach (array_slice($count, 0, 50, true) as $alb => $n)
  {
    $out[] = array('alb' => $alb === 0 ? null : (int)$alb, 'n' => (int)$n);
  }
  return array('total' => count($home), 'albums' => $out);
}

// ---------------------------------------------------------------------------------------------
// Réconciliation : tags de Piwigo dont le nom ne se retrouve pas avec un chemin dans les fichiers
// ---------------------------------------------------------------------------------------------

function tagmanager_norm_cmp($s)
{
  return trim(preg_replace('/\s+/', ' ', tagmanager_fold($s)));
}

/**
 * @return array liste de lignes : id, name, n, status, why, act, target, conf
 *   act : merge | rename | place | delete | skip
 */
function tagmanager_data_recon()
{
  @set_time_limit(60);

  $valid = array();
  foreach (query2array('
SELECT t.id, t.name, p.path
  FROM ' . TAGMANAGER_PATHS_TABLE . ' p JOIN ' . TAGS_TABLE . ' t ON t.id = p.tag_id
  WHERE p.kind = \'tag\' AND p.status = \'ok\'
;') as $v)
  {
    if (!tagmanager_is_reserved($v['id'], $v['name'], $v['path']))
    {
      $valid[] = $v['name'];
    }
  }

  $rows = query2array('
SELECT t.id, t.name, p.status, p.sample_image_id,
       (SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' it JOIN ' . IMAGES_TABLE . ' i ON i.id = it.image_id WHERE it.tag_id = t.id) AS n
  FROM ' . TAGMANAGER_PATHS_TABLE . ' p JOIN ' . TAGS_TABLE . ' t ON t.id = p.tag_id
  WHERE p.kind = \'tag\' AND p.status <> \'ok\'
  ORDER BY t.name
;');

  $valid_set = array();
  foreach ($valid as $v)
  {
    $valid_set[tagmanager_norm_cmp($v)] = true;
  }

  $out = array();
  foreach ($rows as $r)
  {
    if (tagmanager_is_reserved($r['id'], $r['name'], null))
    {
      continue;
    }
    $name = $r['name'];
    $n = (int)$r['n'];
    // 1.8.8 : un tag attaché à aucune photo n'a rien à réconcilier (aucun fichier ne le porte) ; il est rangé
    // dans « (sans photo) », où on peut le supprimer (cas réel : ancien tag tronqué « …(Siem » après renommage)
    if ($n === 0)
    {
      continue;
    }
    $row = array('id' => (int)$r['id'], 'name' => $name, 'n' => $n, 'status' => $r['status'],
      'why' => '', 'act' => 'skip', 'target' => '', 'conf' => 'faible');

    // Noms de dernier niveau présents dans les fichiers témoins : jusqu'à 6 photos du tag, réparties
    // sur toute la liste (un seul fichier peut n'avoir aucun chemin alors que d'autres l'ont)
    $file_leaves = array();
    if ($r['status'] === 'flat')
    {
      $ids = query2array('SELECT image_id FROM ' . IMAGE_TAG_TABLE . ' WHERE tag_id = ' . intval($r['id']) . ' ORDER BY image_id;', null, 'image_id');
      $pick = array();
      $cnt = count($ids);
      $take = min(6, $cnt);
      for ($k = 0; $k < $take; $k++)
      {
        $pick[] = intval($ids[(int)floor($k * $cnt / $take)]);
      }
      if ($r['sample_image_id'] && !in_array((int)$r['sample_image_id'], $pick, true))
      {
        $pick[] = (int)$r['sample_image_id'];
      }
      foreach (empty($pick) ? array() : query2array('SELECT path FROM ' . IMAGES_TABLE . ' WHERE id IN (' . implode(',', $pick) . ');') as $img)
      {
        $paths = tagmanager_read_hierarchy(tagmanager_resolve_path($img['path']));
        if ($paths)
        {
          foreach ($paths as $p)
          {
            $file_leaves[] = end($p);
          }
        }
      }
      $file_leaves = array_values(array_unique($file_leaves));
    }

    // Candidat le plus proche, parmi les tags valides puis les noms lus dans le fichier
    $best = null;
    $best_pct = 0;
    $best_valid = false;
    foreach (array_merge($valid, $file_leaves) as $idx => $cand)
    {
      if (tagmanager_norm_cmp($cand) === tagmanager_norm_cmp($name) || preg_match('/^[>|\/]/', trim($cand)))
      {
        continue; // même nom, ou nom mal formé (commence par un séparateur de niveau)
      }
      similar_text(tagmanager_norm_cmp($name), tagmanager_norm_cmp($cand), $pct);
      if ($pct > $best_pct)
      {
        $best_pct = $pct;
        $best = $cand;
        $best_valid = isset($valid_set[tagmanager_norm_cmp($cand)]);
      }
    }

    if ($r['status'] === 'nofile')
    {
      $row['why'] = tagmanager_t('Fichiers illisibles depuis le serveur');
    }
    elseif ($best !== null && $best_pct >= 80)
    {
      $row['act'] = $best_valid ? 'merge' : 'rename';
      $row['target'] = $best;
      $row['conf'] = ($best_pct >= 88) ? 'haute' : 'moyenne';
      $row['why'] = $best_valid ? tagmanager_t('Nom très proche de « %s »', $best) : tagmanager_t('Nom très proche de « %s » (présent dans le fichier, absent de Piwigo)', $best);
    }
    elseif ($n === 0)
    {
      $row['act'] = 'delete';
      $row['conf'] = 'moyenne';
      $row['why'] = tagmanager_t('Aucune photo rattachée');
    }
    else
    {
      $row['act'] = 'place';
      $row['why'] = tagmanager_t('Aucun niveau parent trouvé dans les fichiers testés');
    }

    $out[] = $row;
  }

  // Un même nom pour une personne et un tag ordinaire (homonyme, relevé par l'indexation) : une seule
  // ligne « Séparer », que le tag soit inscrit ou non comme visage dans le registre de face_tag.
  tagmanager_ensure_homonym_table();
  $homonyms = array();
  foreach (query2array('
SELECT t.id, t.name, h.person_path, p.path,
       (SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' it JOIN ' . IMAGES_TABLE . ' i ON i.id = it.image_id WHERE it.tag_id = t.id) AS n
  FROM ' . TAGMANAGER_HOMONYMS_TABLE . ' h JOIN ' . TAGS_TABLE . ' t ON t.id = h.tag_id
    LEFT JOIN ' . TAGMANAGER_PATHS_TABLE . ' p ON p.tag_id = t.id AND p.kind = \'tag\' AND p.status = \'ok\'
  ORDER BY t.name
;') as $h)
  {
    if (tagmanager_is_reserved($h['id'], $h['name'], null))
    {
      continue;
    }
    $homonyms[(int)$h['id']] = true;
    if (strpos($h['person_path'], '*') === 0)
    {
      // Cadre de visage à ce nom et plusieurs chemins, aucun sous une racine réservée (voir l'indexeur)
      $cands = array_map(function ($p) { return str_replace('|', ' › ', $p); }, explode("\t", substr($h['person_path'], 1)));
      $out[] = array('id' => (int)$h['id'], 'name' => $h['name'], 'n' => (int)$h['n'], 'status' => 'split',
        'chip' => tagmanager_t('personne à vérifier'),
        'why' => tagmanager_t('« %s » a un cadre de visage (c\'est une personne) et plusieurs chemins : %s. Aucun n\'est sous une racine réservée (%s) : le plugin ne sait pas lequel est la personne.', $h['name'], implode(' ; ', $cands), implode(', ', tagmanager_reserved_roots())),
        'fix' => tagmanager_t('Solution : ajouter la racine des personnes dans Paramètres › Tags de visages, puis relancer l\'indexation.'),
        'act' => 'none', 'target' => '', 'conf' => 'faible');
      continue;
    }
    $where =($h['path'] && !tagmanager_is_reserved_root($h['path'])) ? ' (' . str_replace('|', ' › ', implode('|', array_slice(explode('|', $h['path']), 0, -1))) . ')' : '';
    $out[] = array('id' => (int)$h['id'], 'name' => $h['name'], 'n' => (int)$h['n'], 'status' => 'split',
      'chip' => tagmanager_t('personne et tag ordinaire'),
      'why' => tagmanager_t('« %s » sert à deux choses : c\'est le nom d\'une personne (cadre de visage) et un tag ordinaire%s. Piwigo n\'a qu\'un seul tag pour les deux et ne peut pas les distinguer.', $h['name'], $where),
      'fix' => tagmanager_t('Solution : donner un autre nom au tag ordinaire. La personne garde le nom « %s ».', $h['name']),
      'act' => 'split', 'target' => $h['name'] . ' (tag)', 'conf' => 'faible');
  }

  // Nom vu en cadre de visage (hors liste de face_tag) mais rangé sous un chemin ordinaire : homonyme pas encore
  // repéré (cadre « Bretagne » et ALBUM|Bretagne) ou personne sous une racine non réservée (People|Paul).
  // Le tag reste visible (non protégé) tant que ce n'est pas tranché.
  $unrooted = array_diff_key(tagmanager_face_unrooted_ids(), $homonyms);
  if (!empty($unrooted))
  {
    foreach (query2array('
SELECT t.id, t.name, f.sample_image_id, i.file,
       (SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' it WHERE it.tag_id = t.id) AS n
  FROM ' . TAGS_TABLE . ' t
    JOIN ' . TAGMANAGER_FACES_TABLE . ' f ON f.tag_id = t.id
    LEFT JOIN ' . IMAGES_TABLE . ' i ON i.id = f.sample_image_id
  WHERE t.id IN (' . implode(',', array_keys($unrooted)) . ')
  ORDER BY t.name
;') as $u)
    {
      $p = $unrooted[(int)$u['id']];
      $out[] = array('id' => (int)$u['id'], 'name' => $u['name'], 'n' => (int)$u['n'], 'status' => 'split',
        'chip' => tagmanager_t('personne à vérifier'),
        'why' => tagmanager_t('« %s » est le nom d\'un cadre de visage, mais les fichiers le rangent aussi sous un chemin ordinaire : %s. Soit c\'est un même nom pour une personne et un tag ordinaire (Piwigo n\'a qu\'un tag pour les deux), soit la racine des personnes de ce chemin n\'est pas dans Paramètres › Tags de visages (%s).', $u['name'], str_replace('|', ' › ', $p), implode(', ', tagmanager_reserved_roots())),
        'fix' => tagmanager_t('Solution : « Séparer » donne un autre nom au tag ordinaire (la personne garde « %s ») ; ou ajouter la racine dans les Paramètres puis relancer l\'indexation.', $u['name']),
        'photos' => $u['sample_image_id'] ? array(array('id' => (int)$u['sample_image_id'], 'file' => (string)$u['file'], 'frames' => array($u['name']))) : array(),
        'act' => 'split', 'target' => $u['name'] . ' (tag)', 'conf' => 'faible');
    }
  }

  // Tag inscrit comme visage par face_tag alors que ses fichiers le rangent ailleurs, sans personne de ce
  // nom : face_tag ne retire jamais un nom de son registre (cadre de visage supprimé, ex. le chien « Arak »).
  $over = tagmanager_face_registry_overridden();
  $over = array_diff_key($over, $homonyms);
  if (!empty($over))
  {
    foreach (query2array('
SELECT t.id, t.name,
       (SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' it JOIN ' . IMAGES_TABLE . ' i ON i.id = it.image_id WHERE it.tag_id = t.id) AS n
  FROM ' . TAGS_TABLE . ' t
  WHERE t.id IN (' . implode(',', array_keys($over)) . ')
  ORDER BY t.name
;') as $f)
    {
      $grp = implode('|', array_slice(explode('|', $over[(int)$f['id']]), 0, -1));
      $out[] = array('id' => (int)$f['id'], 'name' => $f['name'], 'n' => (int)$f['n'], 'status' => 'unface',
        'chip' => tagmanager_t('marqué visage à tort'), 'group' => str_replace('|', ' › ', $grp),
        'why' => tagmanager_t('« %s » est marqué comme visage, mais aucune photo lue n\'a de cadre de visage à ce nom : ses photos le rangent sous %s. Il est donc caché comme une personne alors que c\'est un tag ordinaire.', $f['name'], str_replace('|', ' › ', $grp !== '' ? $grp : $over[(int)$f['id']])),
        'fix' => tagmanager_t('Solution : le retirer de la liste des visages. Aucun fichier n\'est modifié.'),
        'act' => 'unface', 'target' => '', 'conf' => 'faible');
    }
  }

  // Tag de visage attaché dans Piwigo à des photos dont le fichier n'a ni cadre ni chemin à ce nom
  // (contrôle des visages de l'indexation, voir tagmanager_face_check_batch())
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FACE_CHECKS_TABLE)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    if (function_exists('tagmanager_ensure_face_checks_table'))
    {
      tagmanager_ensure_face_checks_table(); // colonne « frames » ajoutée en 1.7a.4
    }
    // nombre de photos par tag et par statut (face = cadre ; path = chemin de personne sans cadre ; none = rien)
    $count = array();
    foreach (query2array('
SELECT c.tag_id, c.status, COUNT(*) AS n
  FROM ' . TAGMANAGER_FACE_CHECKS_TABLE . ' c
    JOIN ' . IMAGE_TAG_TABLE . ' it ON it.image_id = c.image_id AND it.tag_id = c.tag_id
  GROUP BY c.tag_id, c.status
;') as $p)
    {
      $count[(int)$p['tag_id']][$p['status']] = (int)$p['n'];
    }
    $registry = array_flip(tagmanager_face_registry_ids());
    $roots = tagmanager_reserved_roots();
    // 1.8.5 : photos dont le cadre porte une autre orthographe que Piwigo confond avec ce tag (même nom d'URL,
    // ex. cadre « Anne-Marie », tag « Anne Marie ») : signalées une seule fois, plus bas (« deux orthographes »)
    $url_twins = tagmanager_frame_url_twins();
    $by_tag = array();
    foreach (query2array('
SELECT c.tag_id, t.name, c.image_id, i.file, c.frames, c.status
  FROM ' . TAGMANAGER_FACE_CHECKS_TABLE . ' c
    JOIN ' . TAGS_TABLE . ' t ON t.id = c.tag_id
    JOIN ' . IMAGES_TABLE . ' i ON i.id = c.image_id
    JOIN ' . IMAGE_TAG_TABLE . ' it ON it.image_id = c.image_id AND it.tag_id = c.tag_id
  WHERE c.status IN (\'none\', \'path\')
  ORDER BY t.name, c.image_id
;') as $f)
    {
      $k = (int)$f['tag_id'];
      if (isset($url_twins['pair'][(int)$f['image_id'] . '|' . $k]))
      {
        if (isset($count[$k][$f['status']]))
        {
          $count[$k][$f['status']]--;
        }
        continue;
      }
      if (!isset($by_tag[$k]))
      {
        $by_tag[$k] = array('name' => $f['name'], 'photos' => array());
      }
      $by_tag[$k]['photos'][] = array('id' => (int)$f['image_id'], 'file' => $f['file'],
        'frames' => $f['frames'] === '' ? array() : explode("\t", $f['frames']),
        'note' => $f['status'] === 'path'
          ? tagmanager_t('visage sans cadre : mot-clé %s › %s seul', $roots[0], $f['name'])
          : tagmanager_t('tag Piwigo seul : ni cadre ni mot-clé « %s » dans le fichier', $f['name']));
    }
    foreach ($by_tag as $tid => $b)
    {
      $n = count($b['photos']);
      if (isset($over[$tid]))
      {
        continue; // déjà signalé plus haut (« marqué visage à tort » d'après le chemin)
      }
      $c = isset($count[$tid]) ? $count[$tid] : array();
      $nf = isset($c['face']) ? $c['face'] : 0;
      $np = isset($c['path']) ? $c['path'] : 0;
      $nn = isset($c['none']) ? $c['none'] : 0;
      // Aucun cadre ni chemin de personne nulle part (cas « macareux » : tag de visage sur une photo dont le seul cadre
      // s'appelle « @ macareux ») : on propose aussi « Ce n'est pas un visage ».
      $no_frame_anywhere = $nf === 0 && $np === 0 && isset($registry[$tid]);
      $parts = array();
      if ($np > 0)
      {
        $parts[] = tagmanager_t('%s photo(s) : visage sans cadre (le fichier n\'a que le mot-clé de la personne)', $np);
      }
      if ($nn > 0)
      {
        $parts[] = tagmanager_t('%s photo(s) : tag Piwigo seul (ni cadre ni mot-clé à ce nom dans le fichier : tag ajouté avec l\'éditeur de Piwigo, ou cadre supprimé)', $nn);
      }
      $why = ($nf > 0
          ? tagmanager_t('« %s » a un cadre de visage sur %s photo(s). Sur les autres :', $b['name'], $nf)
          : (isset($registry[$tid])
            ? tagmanager_t('« %s » est un tag de visage (liste de face_tag), mais aucune de ses photos n\'a de cadre à ce nom :', $b['name'])
            : tagmanager_t('« %s » est le nom d\'un cadre de visage dans un fichier, mais aucune de ses photos dans Piwigo n\'a de cadre à ce nom :', $b['name'])))
        . ' ' . implode(' ; ', $parts) . '.';
      $out[] = array('id' => $tid, 'name' => $b['name'], 'n' => $n, 'status' => 'facenone',
        'chip' => tagmanager_t('visage sans cadre'),
        'why' => $why,
        'fix' => $no_frame_anywhere
          ? tagmanager_t('Solution : sur chaque photo, retirer « %s » dans Piwigo, ou dessiner le cadre « %s ». « Ignorer » : c\'est bien la personne, sans cadre. « Ce n\'est pas un visage » : « %s » est un tag ordinaire, à retirer de la liste des visages (aucun fichier modifié).', $b['name'], $b['name'], $b['name'])
          : tagmanager_t('Solution : dessiner le cadre « %s » dans digiKam ou face_tag_editor ; si ce n\'est pas la personne, retirer « %s » de la photo dans Piwigo. « Ignorer » : c\'est bien la personne, sans cadre.', $b['name'], $b['name']),
        'photos' => array_slice($b['photos'], 0, 50),
        'unface' => $no_frame_anywhere,
        'act' => 'faceignore', 'target' => '', 'conf' => 'faible');
    }
  }

  // Cadres de visage relevés par le contrôle sans tag Piwigo à leur nom, ou dont le tag n'est pas sur la photo
  // (ex. cadre « @ macareux » et aucun tag « @ macareux » : la personne n'apparaît dans aucune recherche).
  // État vérifié ici, au moment de l'affichage : un tag créé ou rattaché depuis fait disparaître la ligne.
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FRAME_ISSUES_TABLE)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    if (function_exists('tagmanager_ensure_frame_issues_table'))
    {
      tagmanager_ensure_frame_issues_table(); // colonne « src » ajoutée en 1.7a.7
    }
    $tag_by_fold = array();
    $res = pwg_query('SELECT id, name FROM ' . TAGS_TABLE . ';');
    while ($t = pwg_db_fetch_assoc($res))
    {
      $tag_by_fold[tagmanager_fold($t['name'])] = array((int)$t['id'], $t['name']);
    }
    $groups = array();
    $twin_groups = array();
    $url_twins = isset($url_twins) ? $url_twins : tagmanager_frame_url_twins();
    foreach (query2array('
SELECT f.image_id, f.name, i.file, f.src
  FROM ' . TAGMANAGER_FRAME_ISSUES_TABLE . ' f JOIN ' . IMAGES_TABLE . ' i ON i.id = f.image_id
  ORDER BY f.name, f.image_id
;') as $f)
    {
      $fk = tagmanager_fold($f['name']);
      $tag = isset($tag_by_fold[$fk]) ? $tag_by_fold[$fk] : null;
      if ($f['src'] !== '')
      {
        continue; // relevé d'une version de développement (1.7a.7 provisoire), effacé à la prochaine lecture
      }
      if ($tag)
      {
        $on = pwg_db_fetch_row(pwg_query('SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' WHERE image_id = ' . (int)$f['image_id'] . ' AND tag_id = ' . $tag[0] . ';'));
        if ((int)$on[0] > 0)
        {
          continue; // rattaché depuis le contrôle
        }
      }
      elseif (isset($url_twins['frame'][(int)$f['image_id'] . '|' . $fk]))
      {
        // 1.8.5 : Piwigo range ce cadre sous un tag d'une autre orthographe (même nom d'URL)
        $tw = $url_twins['frame'][(int)$f['image_id'] . '|' . $fk];
        $gk = 'url|' . $fk . '|' . $tw[0];
        if (!isset($twin_groups[$gk]))
        {
          $twin_groups[$gk] = array('name' => $f['name'], 'tag' => $tw, 'photos' => array());
        }
        $twin_groups[$gk]['photos'][] = array('id' => (int)$f['image_id'], 'file' => $f['file'], 'frames' => array($f['name']));
        continue;
      }
      if (!isset($groups[$fk]))
      {
        $groups[$fk] = array('name' => $f['name'], 'tag' => $tag, 'photos' => array());
      }
      $groups[$fk]['photos'][] = array('id' => (int)$f['image_id'], 'file' => $f['file'], 'frames' => array($f['name']));
    }
    foreach ($groups as $g)
    {
      $n = count($g['photos']);
      // Nom proche dans Piwigo : faute de frappe dans le cadre (« Claude Chevalier » / « Claude Chevallier »)
      $near = '';
      if (!$g['tag'])
      {
        $best = 0;
        $fk = tagmanager_fold($g['name']);
        foreach ($tag_by_fold as $k => $t)
        {
          if (abs(strlen($k) - strlen($fk)) > 4) { continue; }
          similar_text($fk, $k, $pct);
          if ($pct > $best) { $best = $pct; $near = $t[1]; }
        }
        if ($best < 85) { $near = ''; }
      }
      $out[] = array('id' => $g['tag'] ? $g['tag'][0] : 0, 'name' => $g['name'], 'n' => $n, 'status' => 'framenotag',
        'chip' => $g['tag'] ? tagmanager_t('cadre non rattaché') : tagmanager_t('cadre sans tag'),
        'why' => ($g['tag']
          ? tagmanager_t('%s photo(s) ont un cadre de visage « %s », mais le tag « %s » n\'est pas attaché à ces photos dans Piwigo : la personne n\'y est pas retrouvée par les recherches.', $n, $g['name'], $g['tag'][1])
          : tagmanager_t('%s photo(s) ont un cadre de visage « %s », mais Piwigo n\'a aucun tag « %s » : la personne n\'est retrouvée par aucune recherche.', $n, $g['name'], $g['name']))
          . ($near !== '' ? ' ' . tagmanager_t('Nom proche dans Piwigo : « %s » (faute de frappe dans le cadre ?).', $near) : ''),
        'fix' => tagmanager_t('Solution : resynchroniser les métadonnées de ces photos dans Piwigo (Gestion par lot › action « Synchroniser les métadonnées »), ou ouvrir la photo avec face_tag, qui crée et attache le tag ; si le nom du cadre est une erreur, le corriger dans digiKam ou face_tag_editor.'),
        'photos' => array_slice($g['photos'], 0, 50),
        'act' => 'none', 'target' => '', 'conf' => 'faible');
    }
    foreach ($twin_groups as $g)
    {
      $n = count($g['photos']);
      $out[] = array('id' => $g['tag'][0], 'name' => $g['name'], 'n' => $n, 'status' => 'framenotag',
        'chip' => tagmanager_t('deux orthographes'),
        'why' => tagmanager_t('%s photo(s) ont un cadre de visage « %s », alors que la personne s\'appelle « %s » dans Piwigo. Piwigo confond les deux orthographes (il remplace les caractères spéciaux pour former le nom d\'URL du tag, ici « %s ») et range ce cadre sous « %s » : la photo y paraît juste. Pour digiKam et les fichiers, ce sont deux personnes différentes.', $n, $g['name'], $g['tag'][1], $g['tag'][2], $g['tag'][1]),
        'fix' => tagmanager_t('Solution : renommer le tag « %s » en « %s » dans Piwigo (Photos › Tags) : le cadre et le tag portent alors le même nom. Si d\'autres photos ont un cadre « %s », garder plutôt une seule orthographe dans digiKam (fusionner les deux personnes), puis écrire les métadonnées dans les fichiers.', $g['tag'][1], $g['name'], $g['tag'][1]),
        'photos' => array_slice($g['photos'], 0, 50),
        'act' => 'none', 'target' => '', 'conf' => 'faible');
    }
  }

  return $out;
}

/**
 * 1.8.5 : cadres de visage dont le nom n'a pas de tag Piwigo à la même orthographe (comparaison sans casse ni
 * accents) mais dont Piwigo trouve un tag par le nom d'URL, comme tag_id_from_tag_name() : il remplace les
 * caractères spéciaux (render_tag_url / str2url), « Anne-Marie » et « Anne Marie » donnent « anne-marie ».
 * Seulement si ce tag est attaché à la photo (Piwigo a bien rangé le cadre sous ce tag).
 * @return array frame : « image|nom replié » => array(id, nom, url_name) du tag ; pair : « image|tag » => true
 */
function tagmanager_frame_url_twins()
{
  $out = array('frame' => array(), 'pair' => array());
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FRAME_ISSUES_TABLE)) . '\';');
  if (pwg_db_num_rows($r) === 0)
  {
    return $out;
  }
  $fold = array();
  $url = array();
  $res = pwg_query('SELECT id, name, url_name FROM ' . TAGS_TABLE . ';');
  while ($t = pwg_db_fetch_assoc($res))
  {
    $fold[tagmanager_fold($t['name'])] = true;
    if ($t['url_name'] !== '' && !isset($url[$t['url_name']]))
    {
      $url[$t['url_name']] = array((int)$t['id'], $t['name'], $t['url_name']);
    }
  }
  $issues = query2array('SELECT image_id, name FROM ' . TAGMANAGER_FRAME_ISSUES_TABLE . ' WHERE src = \'\';');
  foreach ($issues as $f)
  {
    $fk = tagmanager_fold($f['name']);
    if (isset($fold[$fk]))
    {
      continue; // même orthographe : cas ordinaire (cadre non rattaché)
    }
    $u = trigger_change('render_tag_url', trim($f['name']));
    if (!isset($url[$u]))
    {
      continue;
    }
    $tag = $url[$u];
    $on = pwg_db_fetch_row(pwg_query('SELECT COUNT(*) FROM ' . IMAGE_TAG_TABLE . ' WHERE image_id = ' . (int)$f['image_id'] . ' AND tag_id = ' . $tag[0] . ';'));
    if ((int)$on[0] === 0)
    {
      continue;
    }
    $out['frame'][(int)$f['image_id'] . '|' . $fk] = $tag;
    $out['pair'][(int)$f['image_id'] . '|' . $tag[0]] = true;
  }
  return $out;
}

/**
 * « Ignorer » sur une ligne « visage sans cadre » : ces photos portent bien la personne, sans cadre.
 * Seul le statut du contrôle change (aucun fichier, aucun tag) ; il reste ignoré aux contrôles suivants.
 */
function tagmanager_face_ignore($tag_id)
{
  $tag_id = (int)$tag_id;
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FACE_CHECKS_TABLE)) . '\';');
  if ($tag_id <= 0 || pwg_db_num_rows($r) === 0)
  {
    return array('ok' => false, 'error' => tagmanager_t('Rien à ignorer.'));
  }
  pwg_query('UPDATE ' . TAGMANAGER_FACE_CHECKS_TABLE . ' SET status = \'ignored\' WHERE tag_id = ' . $tag_id . ' AND status IN (\'none\', \'path\');');
  return array('ok' => true, 'n' => pwg_db_changes());
}

/**
 * « Ce n'est pas un visage » : retire de la liste des visages de face_tag (table facetag_person_tags)
 * un tag que les fichiers rangent hors racine réservée. La ligne est SUPPRIMÉE, comme le fait
 * face_tag_editor : si un cadre de ce nom est dessiné plus tard, face_tag l'inscrira de nouveau.
 * Vérifie d'abord, en lisant les fichiers du tag (300 au plus), qu'aucune photo ne le porte comme
 * personne ; sinon c'est un homonyme : il est enregistré comme tel (la ligne devient « Séparer »).
 * Table absente : refus, rien n'est créé.
 */
function tagmanager_face_unflag($tag_id)
{
  global $prefixeTable;
  include_once(dirname(__FILE__) . '/struct.php');
  $tag_id = (int)$tag_id;
  $t = $prefixeTable . 'facetag_person_tags';
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', $t)) . '\';');
  if (pwg_db_num_rows($r) === 0)
  {
    return array('ok' => false, 'error' => tagmanager_t('Aucune liste de visages (face_tag / face_tag_editor non installé) : rien à corriger.'));
  }
  $over = tagmanager_face_registry_overridden();
  // Autre cas accepté : le contrôle des visages n'a trouvé, sur aucune photo du tag, ni cadre ni chemin de personne
  $no_face = false;
  $r = pwg_query('SHOW TABLES LIKE \'' . pwg_db_real_escape_string(str_replace('_', '\\_', TAGMANAGER_FACE_CHECKS_TABLE)) . '\';');
  if (pwg_db_num_rows($r) > 0)
  {
    $c = pwg_db_fetch_assoc(pwg_query('
SELECT SUM(c.status IN (\'face\', \'path\')) AS pos, SUM(c.status = \'none\') AS neg
  FROM ' . TAGMANAGER_FACE_CHECKS_TABLE . ' c
    JOIN ' . IMAGE_TAG_TABLE . ' it ON it.image_id = c.image_id AND it.tag_id = c.tag_id
  WHERE c.tag_id = ' . $tag_id . '
;'));
    $no_face = $c && (int)$c['pos'] === 0 && (int)$c['neg'] > 0 && in_array($tag_id, tagmanager_face_registry_ids(), true);
  }
  if (!isset($over[$tag_id]) && !$no_face)
  {
    return array('ok' => false, 'error' => tagmanager_t('Ce tag n\'est pas marqué comme visage, ou ses photos ne le rangent pas hors de « Personnes ».'));
  }
  $name = query2array('SELECT name FROM ' . TAGS_TABLE . ' WHERE id = ' . $tag_id . ';', null, 'name');
  $name = $name ? $name[0] : '';
  $scan = tagmanager_usage_scan($tag_id, $name, 300);
  if (!empty($scan['face']) && $scan['person_path'] === null)
  {
    // Cadre de visage à ce nom : c'est une personne, même si son chemin n'est pas sous une racine réservée
    // (réglage vide ou autre langue : People|…). Rien n'est retiré de la liste des visages.
    return array('ok' => false, 'error' => tagmanager_t('« %s » a un cadre de visage sur %s photo(s) : c\'est bien une personne. Rien n\'a été retiré de la liste des visages. Si ses chemins ne sont pas sous « %s », ajoutez leur racine dans Paramètres › Tags de visages.', $name, count($scan['face']), implode(', ', tagmanager_reserved_roots())));
  }
  if (!empty($scan['person']) || !empty($scan['both']))
  {
    tagmanager_ensure_homonym_table();
    $any = !empty($scan['both']) ? $scan['both'][0] : $scan['person'][0];
    tagmanager_record_homonym($tag_id, $scan['person_path'], $any, time());
    $n = count($scan['person']) + count($scan['both']);
    return array('ok' => false, 'homonym' => true, 'error' => tagmanager_t('« %s » est bien une personne sur %s photo(s) (%s) : ce n\'est pas une erreur de la liste des visages, mais un même nom pour une personne et un tag ordinaire. La ligne propose maintenant « Séparer ».', $name, $n, str_replace('|', ' › ', $scan['person_path'])));
  }
  pwg_query('DELETE FROM `' . $t . '` WHERE tag_id = ' . $tag_id . ' AND is_face_tag = 1;');
  return array('ok' => true, 'name' => $name, 'read' => $scan['read'], 'total' => $scan['total']);
}

// ---------------------------------------------------------------------------------------------
// Réglages
// ---------------------------------------------------------------------------------------------

/**
 * Racine des personnes créée par digiKam selon sa langue (tag « People », contexte « People on your photos »,
 * core/libs/database/tags/facetags.cpp) : traductions lues dans les catalogues officiels KDE
 * (websvn.kde.org/trunk/l10n-kf6/<langue>/messages/digikam/digikam.po, 20/11/2026) : fr Personnes, en/ja People,
 * de Personen, it Persone, es Personas, pt/pt_BR Pessoas, nl Mensen, ca Persones, sv/da Personer, pl Ludzie,
 * cs Lidé, ru/uk Люди, zh_CN 人物. « Personnes » est aussi écrit en dur par face_tag_editor, quelle que soit la langue.
 */
function tagmanager_known_person_roots()
{
  return array('Personnes', 'People', 'Personen', 'Persone', 'Personas', 'Pessoas', 'Mensen', 'Persones',
    'Personer', 'Ludzie', 'Lidé', 'Люди', '人物');
}

/**
 * Valeur par défaut du réglage (rien d'enregistré) : $conf['tag_manager_person_roots'] (main.inc.php : français,
 * anglais, allemand, italien, espagnol ; modifiable dans la configuration locale). Valeur invalide : ces cinq-là.
 */
function tagmanager_default_person_roots()
{
  global $conf;
  $out = array();
  if (isset($conf['tag_manager_person_roots']) && is_array($conf['tag_manager_person_roots']))
  {
    foreach ($conf['tag_manager_person_roots'] as $r)
    {
      $r = trim((string)$r);
      if ($r !== '' && strpos($r, '|') === false && !in_array($r, $out, true))
      {
        $out[] = substr($r, 0, 255);
      }
    }
  }
  return !empty($out) ? $out : array('Personnes', 'People', 'Personen', 'Persone', 'Personas');
}

function tagmanager_settings_defaults()
{
  return array(
    'original' => false,
    'thumb' => 'large',
    'tw' => 300,
    'reserved' => tagmanager_default_person_roots(),
    'rights' => array(
      array('k' => 'g:TagManager', 'who' => 'TagManager', 'type' => 'Groupe', 'p' => array(1, 0, 0)),
    ),
  );
}

function tagmanager_settings_get()
{
  $raw = conf_get_param('tag_manager_config', null);
  $c = is_array($raw) ? $raw : (is_string($raw) ? json_decode($raw, true) : null);
  if (!is_array($c))
  {
    $c = array();
  }
  $def = tagmanager_settings_defaults();
  $c['original'] = isset($c['original']) ? (bool)$c['original'] : $def['original'];
  $c['thumb'] = (isset($c['thumb']) && in_array($c['thumb'], array('medium', 'large', 'xlarge'), true)) ? $c['thumb'] : $def['thumb'];
  $c['tw'] = isset($c['tw']) ? max(90, min(400, (int)$c['tw'])) : $def['tw'];
  $c['rights'] = (isset($c['rights']) && is_array($c['rights'])) ? $c['rights'] : $def['rights'];
  // Liste vide (enregistrée avant 1.7a.1) : « Personnes » par défaut. Sans aucune racine réservée, le plugin
  // ne reconnaît plus une personne dans les chemins (Personnes|Paul serait un tag ordinaire).
  $c['reserved'] = (isset($c['reserved']) && is_array($c['reserved']) && !empty($c['reserved'])) ? array_values($c['reserved']) : $def['reserved'];
  return $c;
}

/** Valide et enregistre. @return array réglages enregistrés */
function tagmanager_settings_save($input)
{
  $in = is_array($input) ? $input : array();
  $rights = array();
  if (isset($in['rights']) && is_array($in['rights']))
  {
    foreach (array_slice($in['rights'], 0, 200) as $r)
    {
      if (!is_array($r) || empty($r['k']) || !preg_match('/^(g|u):/', $r['k']) || empty($r['who']))
      {
        continue;
      }
      $p = isset($r['p']) && is_array($r['p']) ? array_values($r['p']) : array(0, 0, 0);
      $p = array(empty($p[0]) ? 0 : 1, empty($p[1]) ? 0 : 1, empty($p[2]) ? 0 : 1);
      if ($p[2]) { $p[1] = 1; }
      if ($p[1]) { $p[0] = 1; }
      $rights[] = array(
        'k' => substr((string)$r['k'], 0, 255),
        'who' => substr((string)$r['who'], 0, 255),
        'type' => (strpos($r['k'], 'g:') === 0) ? 'Groupe' : 'Utilisateur',
        'p' => $p,
      );
    }
  }

  $reserved = array();
  if (isset($in['reserved']) && is_array($in['reserved']))
  {
    foreach (array_slice($in['reserved'], 0, 20) as $r)
    {
      $r = trim((string)$r);
      if ($r !== '' && strpos($r, '|') === false)
      {
        $reserved[] = substr($r, 0, 255);
      }
    }
  }

  if (empty($reserved))
  {
    return array('error' => tagmanager_t('Indiquez au moins une racine pour les tags de visages (par exemple « Personnes ») : sans elle, le plugin ne reconnaît plus les personnes dans les chemins des fichiers. Rien n\'a été enregistré.'));
  }

  $thumb = (isset($in['thumb']) && in_array($in['thumb'], array('medium', 'large', 'xlarge'), true)) ? $in['thumb'] : 'large';
  $tw = isset($in['tw']) ? max(90, min(400, (int)$in['tw'])) : 300;
  $c = array('original' => !empty($in['original']), 'thumb' => $thumb, 'tw' => $tw, 'reserved' => array_values(array_unique($reserved)), 'rights' => $rights);
  conf_update_param('tag_manager_config', $c, true, function ($v) { return addslashes(json_encode($v)); });
  return $c;
}

/** Données pour l'écran Paramètres : réglages + groupes et utilisateurs candidats. */
function tagmanager_data_settings()
{
  global $conf;

  $groups = query2array('SELECT name FROM ' . GROUPS_TABLE . ' ORDER BY name;', null, 'name');

  $guest = isset($conf['guest_id']) ? intval($conf['guest_id']) : 2;
  $users = query2array('SELECT username FROM ' . USERS_TABLE . ' WHERE id <> ' . $guest . ' ORDER BY username;', null, 'username');

  $c = tagmanager_settings_get();
  return array('original' => $c['original'], 'thumb' => $c['thumb'], 'tw' => $c['tw'], 'reserved' => $c['reserved'], 'rights' => $c['rights'], 'groups' => $groups, 'users' => $users, 'level' => tagmanager_user_level(),
    'face_roots' => tagmanager_face_roots(), 'faces_indexed' => !empty(tagmanager_face_seen_ids()),
    // choix de la liste déroulante « Ajouter » : racines trouvées dans les fichiers, valeur par défaut, autres langues
    'known_roots' => array_values(array_unique(array_merge(array_keys(tagmanager_face_roots()), tagmanager_default_person_roots(), tagmanager_known_person_roots()))));
}

?>
