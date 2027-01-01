<?php
/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Jeedom is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/../../../../core/php/core.inc.php';

/*
 * Plugin M5Dial : un equipement Jeedom par bouton M5Dial.
 *
 * Topics utilises (voir CLAUDE.md du firmware) :
 *   m5dial/<nom>/status        bouton -> "online" / "offline" (retenu, LWT)
 *   m5dial/<nom>/info          bouton -> JSON (version, ip, rssi, ...) retenu
 *   m5dial/<nom>/config        -> bouton : configuration JSON retenue
 *   m5dial/<nom>/config/erreur bouton -> erreur si la config est invalide
 *
 * Le logicalId de l'equipement est le nom du bouton (device.name du
 * config.json local du bouton, ex. "m5dial-test").
 */
class m5dial extends eqLogic {

	const TOPIC_RACINE = 'm5dial';

	// Commandes creees automatiquement sur chaque equipement :
	// logicalId => [nom, type, sous-type, unite, historisee]
	private static $_commandes = array(
		'online'        => array('En ligne', 'info', 'binary', '', 1),
		'version'       => array('Version firmware', 'info', 'string', '', 0),
		'ip'            => array('Adresse IP', 'info', 'string', '', 0),
		'rssi'          => array('Signal Wi-Fi', 'info', 'numeric', 'dBm', 1),
		'config_source' => array('Source de la configuration', 'info', 'string', '', 0),
		'uptime'        => array('Durée de fonctionnement', 'info', 'numeric', 'min', 1),
		'memoire'       => array('Mémoire libre', 'info', 'numeric', 'Ko', 1),
		'config_erreur' => array('Dernière erreur de configuration', 'info', 'string', '', 0),
		'envoyer_config'=> array('Envoyer la configuration', 'action', 'other', '', 0),
		'config_locale' => array('Revenir à la configuration locale', 'action', 'other', '', 0),
		'maj_etat'      => array('État de la mise à jour', 'info', 'string', '', 0),
		'maj_firmware'  => array('Mettre à jour le firmware', 'action', 'other', '', 0),
		'maj_dispo'     => array('Mise à jour disponible', 'info', 'binary', '', 0),
		// Plugin 1.7 / firmware 2.9 : ajoutees en fin de liste pour ne pas
		// decaler l'ordre des commandes existantes.
		'memoire_mini'  => array('Mémoire mini', 'info', 'numeric', 'Ko', 1),
		'plus_gros_bloc'=> array('Plus gros bloc libre', 'info', 'numeric', 'Ko', 1),
	);

	/* ---------------------------------------------------------------- */
	/* Lien avec MQTT Manager                                            */
	/* ---------------------------------------------------------------- */

	// Demande a MQTT Manager de transmettre au plugin tout ce qui arrive
	// sous m5dial/... (appelee a l'installation et a chaque mise a jour).
	public static function enregistrerTopic() {
		if (!class_exists('mqtt2')) {
			log::add(__CLASS__, 'error', __('Le plugin MQTT Manager (mqtt2) est absent', __FILE__));
			return;
		}
		mqtt2::addPluginTopic(__CLASS__, self::TOPIC_RACINE);
		log::add(__CLASS__, 'info', __('Abonnement au topic', __FILE__) . ' ' . self::TOPIC_RACINE);
	}

	// Appelee par MQTT Manager pour chaque message recu sous m5dial/...
	// $_datas = array('m5dial' => array('<nom>' => array('status' => ..., 'info' => array(...))))
	public static function handleMqttMessage($_datas) {
		log::add(__CLASS__, 'debug', 'MQTT : ' . json_encode($_datas, JSON_UNESCAPED_UNICODE));
		if (!isset($_datas[self::TOPIC_RACINE]) || !is_array($_datas[self::TOPIC_RACINE])) {
			return;
		}
		foreach ($_datas[self::TOPIC_RACINE] as $nom => $topics) {
			if (!is_array($topics)) {
				continue;
			}
			$eqLogic = self::byLogicalId($nom, __CLASS__);
			if (!is_object($eqLogic)) {
				// Bouton inconnu sous ce nom. On attend son message info (retenu,
				// publie a chaque connexion) qui contient l'adresse MAC : un simple
				// status ne suffit pas, sinon un bouton renomme ou reinitialise
				// creerait un doublon avant d'etre reconnu.
				$info = (isset($topics['info']) && is_array($topics['info'])) ? $topics['info'] : null;
				if ($info === null) {
					continue;
				}
				$mac = isset($info['mac']) ? self::normaliserMac($info['mac']) : '';
				$eqLogic = ($mac != '') ? self::parMac($mac) : null;
				if (is_object($eqLogic)) {
					// Bouton deja connu (meme MAC) revenu sous un autre nom :
					// on lui rend son equipement et sa configuration.
					$eqLogic->rattacher($nom);
				} else {
					$eqLogic = new m5dial();
					$eqLogic->setEqType_name(__CLASS__);
					$eqLogic->setLogicalId($nom);
					$eqLogic->setName($nom);
					$eqLogic->setIsEnable(1);
					$eqLogic->setIsVisible(1);
					if ($mac != '') {
						$eqLogic->setConfiguration('mac', $mac);
					}
					$eqLogic->save();
					log::add(__CLASS__, 'info', __('Nouveau bouton détecté', __FILE__) . ' : ' . $nom . ($mac != '' ? ' (' . $mac . ')' : ''));
				}
			}
			if ($eqLogic->getIsEnable() != 1) {
				continue;
			}
			$eqLogic->traiterMessages($topics);
		}
	}

	public static function normaliserMac($_mac) {
		return strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $_mac));
	}

	// Equipement deja associe a cette adresse MAC (ou null).
	public static function parMac($_mac) {
		$mac = self::normaliserMac($_mac);
		if ($mac == '') {
			return null;
		}
		foreach (self::byType(__CLASS__) as $eqLogic) {
			if (self::normaliserMac($eqLogic->getConfiguration('mac', '')) == $mac) {
				return $eqLogic;
			}
		}
		return null;
	}

	// Le bouton revient sous un nouveau nom (reinitialisation, renommage) :
	// l'equipement prend ce nom, l'ancien topic de configuration est vide et
	// la configuration est renvoyee sur le nouveau.
	public function rattacher($_nouveauNom) {
		$ancien = $this->getLogicalId();
		if ($ancien == $_nouveauNom) {
			return;
		}
		$this->setLogicalId($_nouveauNom);
		$this->save(true);
		log::add(__CLASS__, 'info', $this->getHumanName() . ' ' . __('reconnu par son adresse MAC', __FILE__) . ' : ' . $ancien . ' -> ' . $_nouveauNom);
		if ($ancien != '' && class_exists('mqtt2')) {
			mqtt2::publish(self::TOPIC_RACINE . '/' . $ancien . '/config', '', array('retain' => true, 'qos' => 1));
		}
		try {
			if (self::decoderConfig($this->getConfiguration('configJson', '')) !== null) {
				$this->envoyerConfiguration();
			}
		} catch (Exception $e) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' ' . __('configuration non renvoyée', __FILE__) . ' : ' . $e->getMessage());
		}
	}

	// Met a jour les commandes info a partir des topics recus.
	public function traiterMessages($_topics) {
		if (isset($_topics['status']) && !is_array($_topics['status'])) {
			$this->checkAndUpdateCmd('online', ($_topics['status'] == 'online') ? 1 : 0);
		}
		if (isset($_topics['info']) && is_array($_topics['info'])) {
			$info = $_topics['info'];
			$correspondance = array(
				'version'        => 'version',
				'ip'             => 'ip',
				'rssi'           => 'rssi',
				'config'         => 'config_source',
				'uptimeMin'      => 'uptime',
				'memoireLibreKo' => 'memoire',
				'memoireMiniKo'  => 'memoire_mini',
				'plusGrosBlocKo' => 'plus_gros_bloc',
			);
			foreach ($correspondance as $cle => $logicalId) {
				if (isset($info[$cle])) {
					$this->checkAndUpdateCmd($logicalId, $info[$cle]);
				}
			}
			// Infos utiles conservees dans la configuration de l'equipement.
			foreach (array('clientId', 'mac', 'ssid') as $cle) {
				$valeur = isset($info[$cle]) ? (($cle == 'mac') ? self::normaliserMac($info[$cle]) : $info[$cle]) : null;
				if ($valeur !== null && $valeur != '' && $this->getConfiguration($cle) != $valeur) {
					$this->setConfiguration($cle, $valeur);
					$this->save(true);
				}
			}
			if (isset($info['version'])) {
				$this->majDisponible();
			}
		}
		// m5dial/<nom>/ota/etat : avancement d'une mise a jour du firmware.
		if (isset($_topics['ota']) && is_array($_topics['ota']) && isset($_topics['ota']['etat'])) {
			$this->checkAndUpdateCmd('maj_etat', $_topics['ota']['etat']);
		}
		// m5dial/<nom>/config/erreur : le topic "config" contient alors un
		// tableau avec la cle "erreur" (le JSON de config lui-meme est ignore).
		if (isset($_topics['config']) && is_array($_topics['config']) && isset($_topics['config']['erreur'])) {
			$this->checkAndUpdateCmd('config_erreur', $_topics['config']['erreur']);
		}
	}

	/* ---------------------------------------------------------------- */
	/* Envoi de la configuration au bouton                               */
	/* ---------------------------------------------------------------- */

	public function getTopicConfig() {
		return self::TOPIC_RACINE . '/' . $this->getLogicalId() . '/config';
	}

	// Publie la configuration JSON de l'equipement (message retenu). La
	// section "device" est retiree : le bouton l'ignore de toute facon (il
	// garde son nom et son broker locaux).
	// Jeedom transforme automatiquement un texte JSON en tableau a la
	// sauvegarde : la configuration peut donc etre lue sous les deux formes.
	// Retourne le tableau, ou null si vide ; exception si JSON invalide.
	public static function decoderConfig($_valeur) {
		if (is_array($_valeur)) {
			return (count($_valeur) > 0) ? $_valeur : null;
		}
		$texte = trim((string) $_valeur);
		if ($texte == '') {
			return null;
		}
		$config = json_decode($texte, true);
		if (!is_array($config)) {
			throw new Exception(__('La configuration n\'est pas un JSON valide', __FILE__) . ' : ' . json_last_error_msg());
		}
		return $config;
	}

	// $_texte : contenu du champ de la page (envoye directement par le bouton
	// "Envoyer", pour ne pas dependre d'une sauvegarde prealable). Il est
	// aussi enregistre dans l'equipement.
	public function envoyerConfiguration($_texte = null) {
		if ($this->getLogicalId() == '') {
			throw new Exception(__('Renseignez le nom du bouton avant d\'envoyer la configuration', __FILE__));
		}
		if ($_texte !== null) {
			$config = self::decoderConfig($_texte);
			if ($config !== null) {
				$this->setConfiguration('configJson', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$this->save(true);
			}
		} else {
			$config = self::decoderConfig($this->getConfiguration('configJson', ''));
		}
		if ($config === null) {
			throw new Exception(__('La configuration est vide', __FILE__));
		}
		unset($config['device']);
		$config = self::completerPlanning($config, $this->getHumanName());
		$config = self::completerPlanningsDistrib($config, $this->getHumanName());
		$config = $this->adapterGroupes($config);
		$message = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if (strlen($message) > 8000) {
			throw new Exception(__('Configuration trop grande pour le bouton (8 Ko maximum)', __FILE__) . ' : ' . strlen($message) . ' ' . __('octets', __FILE__));
		}
		mqtt2::publish($this->getTopicConfig(), $message, array('retain' => true, 'qos' => 1));
		$this->checkAndUpdateCmd('config_erreur', '');
		log::add(__CLASS__, 'info', $this->getHumanName() . ' ' . __('configuration envoyée', __FILE__) . ' (' . strlen($message) . ' ' . __('octets', __FILE__) . ')');
	}

	// Les actions groupees sont une liste libre depuis le plugin 1.13 ; un bouton
	// dont le firmware est anterieur au 3.4 ne connait que les anciens groupes
	// fixes : on lui envoie ceux qui correspondent.
	private function adapterGroupes($_config) {
		if (!isset($_config['groupes']) || !is_array($_config['groupes']) || !isset($_config['groupes'][0])) {
			return $_config;
		}
		$cmd = $this->getCmd('info', 'version');
		$version = is_object($cmd) ? (string) $cmd->execCmd() : '';
		if ($version == '' || version_compare($version, '3.4', '>=')) {
			return $_config;
		}
		$anciens = array();
		$ignores = array();
		foreach ($_config['groupes'] as $groupe) {
			$lumieres = (isset($groupe['categorie']) && $groupe['categorie'] == 'lumieres');
			$etage = isset($groupe['etage']) ? trim($groupe['etage']) : '';
			$cles = array('' => 'tousLesVolets', 'RDC' => 'voletsRDC', '1er' => 'volets1er');
			if ($lumieres) {
				$cle = ($etage == '') ? 'toutesLesLumieres' : '';
			} else {
				$cle = isset($cles[$etage]) ? $cles[$etage] : '';
			}
			if ($cle == '' || isset($anciens[$cle]) || !empty($groupe['sansCompteur'])) {
				$ignores[] = isset($groupe['nom']) ? $groupe['nom'] : '?';
				continue;
			}
			$anciens[$cle] = array(
				($lumieres ? 'allumer' : 'ouvrir') => isset($groupe['action1']) ? intval($groupe['action1']) : 0,
				($lumieres ? 'eteindre' : 'fermer') => isset($groupe['action2']) ? intval($groupe['action2']) : 0
			);
			if ($cle == 'tousLesVolets' && !empty($groupe['info'])) {
				$anciens['heureFermetureAuto'] = array('infoTexte' => intval($groupe['info']));
			}
		}
		$_config['groupes'] = (count($anciens) > 0) ? $anciens : new stdClass();
		if (count($ignores) > 0) {
			log::add(__CLASS__, 'warning', $this->getHumanName() . ' ' . __('actions groupées non envoyées (firmware 3.4 nécessaire, puis renvoyer la configuration)', __FILE__) . ' : ' . implode(', ', $ignores));
		}
		return $_config;
	}

	// Message vide retenu : le bouton efface sa configuration MQTT et revient
	// a son config.json local.
	public function revenirConfigurationLocale() {
		if ($this->getLogicalId() == '') {
			throw new Exception(__('Renseignez le nom du bouton', __FILE__));
		}
		mqtt2::publish($this->getTopicConfig(), '', array('retain' => true, 'qos' => 1));
		log::add(__CLASS__, 'info', $this->getHumanName() . ' ' . __('retour à la configuration locale demandé', __FILE__));
	}

	/* ---------------------------------------------------------------- */
	/* Appairage des nouveaux boutons (core/php/appairage.php)           */
	/* ---------------------------------------------------------------- */

	const APPAIRAGE_DUREE = 900; // une demande expire au bout de 15 min sans nouvelle

	// Demandes en cours, indexees par adresse MAC (sans les demandes expirees).
	public static function lireAppairages() {
		$liste = config::byKey('appairages', __CLASS__, array());
		if (!is_array($liste)) {
			$liste = array();
		}
		foreach ($liste as $mac => $demande) {
			if (time() - intval($demande['date']) > self::APPAIRAGE_DUREE) {
				unset($liste[$mac]);
			}
		}
		return $liste;
	}

	private static function ecrireAppairages($_liste) {
		config::save('appairages', $_liste, __CLASS__);
	}

	// Appelee par le bouton (page publique). Retourne la reponse a lui envoyer.
	public static function demandeAppairage($_mac, $_code, $_nom, $_version, $_ip) {
		$liste = self::lireAppairages();
		if (isset($liste[$_mac]) && $liste[$_mac]['code'] == $_code) {
			if ($liste[$_mac]['etat'] == 'accepte') {
				// Les identifiants ne sont remis qu'a l'adresse IP qui a fait la
				// demande acceptee (meme MAC, meme code, meme IP).
				if ($_ip != '' && isset($liste[$_mac]['ip']) && $liste[$_mac]['ip'] != '' && $liste[$_mac]['ip'] != $_ip) {
					log::add(__CLASS__, 'warning', __('Appairage : demande acceptée mais adresse IP différente, identifiants non transmis', __FILE__) . ' (' . $_mac . ', ' . $_ip . ')');
					return array('etat' => 'attente');
				}
				unset($liste[$_mac]);
				self::ecrireAppairages($liste);
				log::add(__CLASS__, 'info', __('Identifiants transmis au bouton', __FILE__) . ' ' . $_nom . ' (' . $_mac . ')');
				return array_merge(array('etat' => 'accepte'), self::identifiantsBoutons());
			}
			if ($liste[$_mac]['etat'] == 'refuse') {
				unset($liste[$_mac]);
				self::ecrireAppairages($liste);
				return array('etat' => 'refuse');
			}
			$liste[$_mac]['date'] = time();
			$liste[$_mac]['ip'] = $_ip;
			self::ecrireAppairages($liste);
			return array('etat' => 'attente');
		}
		if (!isset($liste[$_mac]) && count($liste) >= 10) {
			return array('etat' => 'erreur', 'message' => 'trop de demandes en cours');
		}
		$liste[$_mac] = array(
			'mac' => $_mac,
			'code' => $_code,
			'nom' => $_nom,
			'version' => $_version,
			'ip' => $_ip,
			'date' => time(),
			'debut' => date('H:i:s'),
			'etat' => 'attente',
		);
		self::ecrireAppairages($liste);
		log::add(__CLASS__, 'info', __('Demande d\'appairage', __FILE__) . ' : ' . $_nom . ' (' . $_mac . ', ' . $_ip . '), code ' . $_code);
		return array('etat' => 'attente');
	}

	public static function reponseAppairage($_mac, $_accepte) {
		$liste = self::lireAppairages();
		if (!isset($liste[$_mac])) {
			throw new Exception(__('Demande introuvable ou expirée', __FILE__));
		}
		if ($_accepte) {
			$infos = self::identifiantsBoutons();
			if ($infos['utilisateur'] == '') {
				throw new Exception(__('Choisissez l\'utilisateur MQTT des boutons dans la configuration du plugin', __FILE__));
			}
		}
		$liste[$_mac]['etat'] = $_accepte ? 'accepte' : 'refuse';
		self::ecrireAppairages($liste);
		log::add(__CLASS__, 'info', __('Appairage', __FILE__) . ' ' . $liste[$_mac]['nom'] . ' : ' . ($_accepte ? __('accepté', __FILE__) : __('refusé', __FILE__)));
	}

	// Utilisateurs MQTT definis dans MQTT Manager (lignes "utilisateur:motdepasse").
	public static function utilisateursMqtt() {
		$utilisateurs = array();
		if (!class_exists('mqtt2')) {
			return $utilisateurs;
		}
		foreach (explode("\n", config::byKey('mqtt::password', 'mqtt2', '')) as $ligne) {
			$parts = explode(':', trim($ligne), 2);
			if (count($parts) == 2 && $parts[0] != '') {
				$utilisateurs[$parts[0]] = $parts[1];
			}
		}
		return $utilisateurs;
	}

	// Mot de passe des mises a jour (ArduinoOTA), genere une fois par le plugin.
	public static function motDePasseOta() {
		$mdp = config::byKey('ota_mdp', __CLASS__, '');
		if ($mdp == '') {
			$mdp = config::genKey(16);
			config::save('ota_mdp', $mdp, __CLASS__);
		}
		return $mdp;
	}

	// Identifiants transmis aux boutons lors de l'appairage.
	public static function identifiantsBoutons() {
		$hote = network::getNetworkAccess('internal', 'ip');
		$port = 1883;
		if (class_exists('mqtt2')) {
			$infos = mqtt2::getFormatedInfos();
			if (isset($infos['ip']) && $infos['ip'] != '' && strpos($infos['ip'], '127.') !== 0) {
				$hote = $infos['ip'];
			}
			if (isset($infos['port']) && intval($infos['port']) > 0) {
				$port = intval($infos['port']);
			}
		}
		$utilisateurs = self::utilisateursMqtt();
		$utilisateur = config::byKey('mqtt_utilisateur', __CLASS__, '');
		if ($utilisateur == '' || !isset($utilisateurs[$utilisateur])) {
			$utilisateur = isset($utilisateurs['m5dial']) ? 'm5dial' : (count($utilisateurs) > 0 ? array_keys($utilisateurs)[0] : '');
		}
		return array(
			'hote' => $hote,
			'port' => $port,
			'utilisateur' => $utilisateur,
			'mdp' => ($utilisateur != '') ? $utilisateurs[$utilisateur] : '',
			'ota' => self::motDePasseOta(),
		);
	}

	/* ---------------------------------------------------------------- */
	/* Mise a jour du firmware depuis Jeedom                             */
	/* ---------------------------------------------------------------- */
	// Le firmware.bin (genere par PlatformIO : .pio/build/m5dial/firmware.bin)
	// est depose dans plugins/m5dial/data/ ; le bouton le telecharge en HTTP.

	public static function dossierFirmware() {
		return __DIR__ . '/../../data';
	}

	// Informations sur le firmware depose : version, taille, date (ou null).
	public static function infoFirmware() {
		$fichier = self::dossierFirmware() . '/firmware.json';
		if (!file_exists($fichier) || !file_exists(self::dossierFirmware() . '/firmware.bin')) {
			return null;
		}
		$info = json_decode(file_get_contents($fichier), true);
		return is_array($info) ? $info : null;
	}

	// Verifie et enregistre un firmware envoye depuis la page du plugin.
	public static function enregistrerFirmware($_cheminTemp, $_nomOrigine) {
		if (strtolower(pathinfo($_nomOrigine, PATHINFO_EXTENSION)) != 'bin') {
			throw new Exception(__('Le fichier doit être un .bin (firmware.bin de PlatformIO)', __FILE__));
		}
		$taille = filesize($_cheminTemp);
		if ($taille < 100000 || $taille > 3300000) {
			throw new Exception(__('Taille de fichier inattendue pour un firmware M5Dial', __FILE__) . ' : ' . $taille . ' ' . __('octets', __FILE__));
		}
		$contenu = file_get_contents($_cheminTemp);
		if (ord($contenu[0]) != 0xE9) {
			throw new Exception(__('Ce fichier n\'est pas une image de firmware ESP32', __FILE__));
		}
		if (!preg_match('/M5DIAL_FW_VERSION=([A-Za-z0-9._-]{1,20});/', $contenu, $m)) {
			throw new Exception(__('Version introuvable dans le fichier : ce n\'est pas un firmware M5Dial (version 2.1 ou plus)', __FILE__));
		}
		$dossier = self::dossierFirmware();
		if (!file_exists($dossier)) {
			mkdir($dossier, 0775, true);
		}
		if (!move_uploaded_file($_cheminTemp, $dossier . '/firmware.bin') && !rename($_cheminTemp, $dossier . '/firmware.bin')) {
			throw new Exception(__('Impossible d\'enregistrer le fichier dans', __FILE__) . ' ' . $dossier);
		}
		$info = array(
			'version' => $m[1],
			'taille' => $taille,
			'md5' => md5($contenu),
			'date' => date('Y-m-d H:i:s'),
		);
		file_put_contents($dossier . '/firmware.json', json_encode($info));
		log::add(__CLASS__, 'info', __('Firmware déposé', __FILE__) . ' : ' . $m[1] . ' (' . $taille . ' ' . __('octets', __FILE__) . ')');
		return $info;
	}

	/* ---- Firmware publie sur GitHub (releases du depot du plugin) ---- */
	// Une release GitHub contient un fichier firmware.bin (compile SANS mot
	// de passe : environnement PlatformIO m5dial_release). Jeedom le
	// telecharge puis le sert aux boutons comme un fichier depose a la main.

	const GITHUB_DEPOT = 'JeromeR60/jeedom-m5dial';

	private static function requeteGithub($_url) {
		$ch = curl_init($_url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_USERAGENT => 'jeedom-m5dial',
			CURLOPT_HTTPHEADER => array('Accept: application/vnd.github+json'),
		));
		$reponse = curl_exec($ch);
		$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$erreur = curl_error($ch);
		curl_close($ch);
		if ($reponse === false || $code != 200) {
			throw new Exception(__('GitHub injoignable ou réponse inattendue', __FILE__) . ' (' . ($erreur != '' ? $erreur : 'HTTP ' . $code) . ')');
		}
		return $reponse;
	}

	// Derniere release : version (tag), date, URL du firmware.bin joint.
	public static function derniereReleaseGithub() {
		$depot = config::byKey('github_depot', __CLASS__, self::GITHUB_DEPOT);
		$release = json_decode(self::requeteGithub('https://api.github.com/repos/' . $depot . '/releases/latest'), true);
		if (!is_array($release) || !isset($release['tag_name'])) {
			throw new Exception(__('Aucune release trouvée sur GitHub', __FILE__) . ' (' . $depot . ')');
		}
		$url = '';
		foreach ((isset($release['assets']) ? $release['assets'] : array()) as $asset) {
			if (substr(strtolower($asset['name']), -4) == '.bin') {
				$url = $asset['browser_download_url'];
				break;
			}
		}
		if ($url == '') {
			throw new Exception(__('La release', __FILE__) . ' ' . $release['tag_name'] . ' ' . __('ne contient pas de fichier .bin', __FILE__));
		}
		$info = array(
			'tag' => $release['tag_name'],
			'nom' => isset($release['name']) ? $release['name'] : '',
			'date' => isset($release['published_at']) ? substr($release['published_at'], 0, 10) : '',
			'url' => $url,
		);
		config::save('github_derniere', $info, __CLASS__);
		return $info;
	}

	// Telecharge le firmware de la derniere release et le depose dans le plugin.
	public static function telechargerFirmwareGithub() {
		$info = self::derniereReleaseGithub();
		$contenu = self::requeteGithub($info['url']);
		$temp = tempnam(jeedom::getTmpFolder(__CLASS__), 'fw');
		file_put_contents($temp, $contenu);
		try {
			$resultat = self::enregistrerFirmware($temp, 'firmware.bin');
		} finally {
			if (file_exists($temp)) {
				unlink($temp);
			}
		}
		$resultat['source'] = 'GitHub ' . $info['tag'];
		foreach (self::byType(__CLASS__) as $eqLogic) {
			$eqLogic->majDisponible();
		}
		log::add(__CLASS__, 'info', __('Firmware récupéré depuis GitHub', __FILE__) . ' : ' . $info['tag'] . ' (v' . $resultat['version'] . ')');
		return $resultat;
	}

	// Verifie et consomme un jeton de telechargement (core/php/firmware.php).
	// Le jeton reste valable 15 min pour permettre les 3 essais du bouton.
	public static function jetonValide($_jeton) {
		$jetons = config::byKey('ota_jetons', __CLASS__, array());
		if (!is_array($jetons) || $_jeton == '' || !isset($jetons[$_jeton])) {
			return false;
		}
		return $jetons[$_jeton] >= time();
	}

	/* ---- Mises a jour disponibles (verification quotidienne) ---- */

	// Version du firmware de la derniere release connue ("firmware-2.3" -> "2.3").
	public static function versionDerniereRelease() {
		$info = config::byKey('github_derniere', __CLASS__, array());
		if (!is_array($info) || !isset($info['tag'])) {
			return '';
		}
		return preg_replace('/^[^0-9]*/', '', $info['tag']);
	}

	// Met a jour la commande "Mise a jour disponible" de ce bouton.
	public function majDisponible($_versionRelease = null) {
		$release = ($_versionRelease === null) ? self::versionDerniereRelease() : $_versionRelease;
		$cmd = $this->getCmd('info', 'version');
		$version = is_object($cmd) ? (string) $cmd->execCmd() : '';
		$dispo = ($release != '' && $version != '' && version_compare($release, $version, '>')) ? 1 : 0;
		$this->checkAndUpdateCmd('maj_dispo', $dispo);
		return $dispo == 1;
	}

	// Appelee chaque nuit (cronDaily) : interroge GitHub, signale les boutons
	// en retard et, si l'option est cochee, les met a jour.
	public static function verifierMisesAJour() {
		try {
			self::derniereReleaseGithub();
		} catch (Exception $e) {
			log::add(__CLASS__, 'warning', __('Vérification des mises à jour impossible', __FILE__) . ' : ' . $e->getMessage());
			return;
		}
		$release = self::versionDerniereRelease();
		$enRetard = array();
		foreach (self::byType(__CLASS__, true) as $eqLogic) {
			if ($eqLogic->majDisponible($release)) {
				$enRetard[] = $eqLogic;
			}
		}
		log::add(__CLASS__, 'info', __('Dernier firmware publié', __FILE__) . ' : ' . $release . ', ' . count($enRetard) . ' ' . __('bouton(s) à mettre à jour', __FILE__));
		if (count($enRetard) == 0) {
			return;
		}
		// Un seul message par nouvelle version.
		if (config::byKey('notif_version', __CLASS__, '') != $release) {
			$noms = array();
			foreach ($enRetard as $eqLogic) {
				$noms[] = $eqLogic->getName();
			}
			message::add(__CLASS__, __('Firmware M5Dial', __FILE__) . ' ' . $release . ' ' . __('disponible pour', __FILE__) . ' : ' . implode(', ', $noms), '', 'm5dial_maj_' . $release);
			config::save('notif_version', $release, __CLASS__);
		}
		if (config::byKey('maj_auto', __CLASS__, 0) != 1) {
			return;
		}
		try {
			$depose = self::infoFirmware();
			if ($depose === null || version_compare($release, $depose['version'], '>')) {
				self::telechargerFirmwareGithub();
			}
		} catch (Exception $e) {
			log::add(__CLASS__, 'error', __('Mise à jour automatique : téléchargement impossible', __FILE__) . ' : ' . $e->getMessage());
			return;
		}
		foreach ($enRetard as $eqLogic) {
			$cmd = $eqLogic->getCmd('info', 'online');
			if (!is_object($cmd) || $cmd->execCmd() != 1) {
				continue;
			}
			try {
				$eqLogic->lancerMajFirmware(false); // firmware deja recupere ci-dessus
			} catch (Exception $e) {
				log::add(__CLASS__, 'error', $eqLogic->getHumanName() . ' ' . $e->getMessage());
			}
		}
	}

	/* ---------------------------------------------------------------- */
	/* Page Planning de l'ecran Chauffage (plugin planningThermo)        */
	/* ---------------------------------------------------------------- */

	// Equipements du plugin planningThermo (liste de l'editeur). Liste vide si
	// le plugin n'est pas installe.
	public static function listePlanningsThermo() {
		$liste = array();
		if (!class_exists('planningThermo')) {
			return $liste;
		}
		foreach (eqLogic::byType('planningThermo') as $eq) {
			$liste[] = array('id' => intval($eq->getId()), 'nom' => $eq->getHumanName(), 'actif' => $eq->getIsEnable() ? 1 : 0, 'thermostat' => intval($eq->getConfiguration('thermostat', 0)));
		}
		return $liste;
	}

	// A l'envoi de la configuration : "chauffage.planning.equipement" (id d'un
	// equipement planningThermo) est complete avec les commandes du planning
	// (retrouvees par leur logicalId), l'info de verrouillage du thermostat et
	// les modes (lettre, libelle, couleur). Sans plugin ou sans equipement
	// valide, la section planning est retiree : le bouton n'affiche pas la page.
	public static function completerPlanning($_config, $_nomBouton = '') {
		if (!isset($_config['chauffage']['planning']) || !is_array($_config['chauffage']['planning'])) {
			return $_config;
		}
		$id = isset($_config['chauffage']['planning']['equipement']) ? intval($_config['chauffage']['planning']['equipement']) : 0;
		$eq = ($id > 0 && class_exists('planningThermo')) ? eqLogic::byId($id) : null;
		if (!is_object($eq) || $eq->getEqType_name() != 'planningThermo' || !$eq->getIsEnable()) {
			if ($id > 0) {
				log::add(__CLASS__, 'warning', $_nomBouton . ' ' . __('planning introuvable ou désactivé, page Planning non envoyée', __FILE__) . ' (' . $id . ')');
			}
			unset($_config['chauffage']['planning']);
			if (count($_config['chauffage']) == 0) {
				$_config['chauffage'] = new stdClass(); // reste un objet JSON
			}
			return $_config;
		}
		$planning = array('equipement' => $id);
		$commandes = array(
			'planning' => 'planningInfo', 'mode' => 'modeInfo', 'until' => 'finInfo',
			'derog' => 'derogInfo', 'suspended' => 'suspenduInfo',
			'derogation' => 'derogationAction', 'cancel' => 'annulerAction',
			'suspend' => 'suspendreAction', 'resume' => 'reprendreAction',
		);
		foreach ($commandes as $logicalId => $cle) {
			$cmd = $eq->getCmd(null, $logicalId);
			if (is_object($cmd)) {
				$planning[$cle] = intval($cmd->getId());
			}
		}
		if (!isset($planning['planningInfo'])) {
			log::add(__CLASS__, 'warning', $_nomBouton . ' ' . __('commande Planning introuvable dans', __FILE__) . ' ' . $eq->getHumanName());
			unset($_config['chauffage']['planning']);
			return $_config;
		}
		$verrou = trim(str_replace('#', '', (string) $eq->getConfiguration('blockCmd', '')));
		if (is_numeric($verrou) && is_object(cmd::byId(intval($verrou)))) {
			$planning['verrouInfo'] = intval($verrou);
		}
		$modes = array();
		$listeModes = $eq->getConfiguration('modes');
		if (!is_array($listeModes) || count($listeModes) == 0) {
			$listeModes = array(
				array('k' => 'C', 'label' => 'Confort', 'color' => '#F0997B'),
				array('k' => 'E', 'label' => 'Eco', 'color' => '#5DCAA5'),
				array('k' => 'N', 'label' => 'Nuit', 'color' => '#AFA9EC'),
			);
		}
		foreach ($listeModes as $mode) {
			if (!is_array($mode) || !isset($mode['k']) || !isset($mode['label'])) continue;
			$couleur = (isset($mode['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', $mode['color'])) ? strtoupper($mode['color']) : '#999999';
			$modes[] = array('k' => strtoupper(substr($mode['k'], 0, 1)), 'label' => $mode['label'], 'color' => $couleur);
			if (count($modes) >= 8) break;
		}
		$planning['modes'] = $modes;
		$_config['chauffage']['planning'] = $planning;
		return $_config;
	}

	/* ---------------------------------------------------------------- */
	/* Ecran Distributeur : planning du plugin planningDistrib           */
	/* ---------------------------------------------------------------- */

	// Equipements du plugin planningDistrib (liste de l'editeur). Liste vide
	// si le plugin n'est pas installe.
	public static function listePlanningsDistrib() {
		$liste = array();
		if (!class_exists('planningDistrib')) {
			return $liste;
		}
		foreach (eqLogic::byType('planningDistrib') as $eq) {
			$liste[] = array('id' => intval($eq->getId()), 'nom' => $eq->getHumanName(), 'actif' => $eq->getIsEnable() ? 1 : 0);
		}
		return $liste;
	}

	// A l'envoi de la configuration : chaque distributeur qui a un
	// "planningEquipement" (id d'un equipement planningDistrib) est complete
	// avec les commandes du planning (logicalId), ses bornes de dose et sa
	// couleur. La distribution manuelle passe alors par la commande
	// "distribute" du planning, pour etre comptee dans « Distribue aujourd'hui ».
	public static function completerPlanningsDistrib($_config, $_nomBouton = '') {
		if (!isset($_config['distributeurs']) || !is_array($_config['distributeurs'])) {
			return $_config;
		}
		$cles = array('planningInfo', 'prevuInfo', 'distribueInfo', 'manuelInfo', 'prochaineInfo', 'derniereDoseInfo', 'derniereHeureInfo', 'distribuerAction', 'couleur');
		foreach ($_config['distributeurs'] as $i => $distrib) {
			if (!is_array($distrib)) continue;
			foreach ($cles as $cle) {
				unset($distrib[$cle]);
			}
			$id = isset($distrib['planningEquipement']) ? intval($distrib['planningEquipement']) : 0;
			if ($id > 0) {
				$eq = class_exists('planningDistrib') ? eqLogic::byId($id) : null;
				if (!is_object($eq) || $eq->getEqType_name() != 'planningDistrib' || !$eq->getIsEnable()) {
					log::add(__CLASS__, 'warning', $_nomBouton . ' ' . __('planning du distributeur introuvable ou désactivé', __FILE__) . ' (' . $id . ')');
				} else {
					$commandes = array(
						'planning' => 'planningInfo', 'todayPlanned' => 'prevuInfo', 'todayDone' => 'distribueInfo',
						'todayManual' => 'manuelInfo', // planningDistrib >= 0.1.6 : distributions manuelles du jour
						'next' => 'prochaineInfo', 'lastDose' => 'derniereDoseInfo', 'lastTime' => 'derniereHeureInfo',
						'distribute' => 'distribuerAction',
					);
					foreach ($commandes as $logicalId => $cle) {
						$cmd = $eq->getCmd(null, $logicalId);
						if (is_object($cmd)) {
							$distrib[$cle] = intval($cmd->getId());
						}
					}
					$min = max(1, intval($eq->getConfiguration('doseMin', 1)));
					$max = max($min, intval($eq->getConfiguration('doseMax', 12)));
					$distrib['doseRange'] = array($min, $max);
					$couleur = (string) $eq->getConfiguration('color', '');
					$distrib['couleur'] = preg_match('/^#[0-9a-fA-F]{6}$/', $couleur) ? strtoupper($couleur) : '#EF9F27';
					if (!isset($distrib['nom']) || trim($distrib['nom']) == '') {
						$distrib['nom'] = $eq->getName();
					}
				}
			}
			$_config['distributeurs'][$i] = $distrib;
		}
		return $_config;
	}

	// Editeur, section Chauffage, bouton « Importer depuis un thermostat » :
	// retrouve les commandes d'un equipement du plugin Thermostat officiel par
	// leur logicalId, et ses modes (commandes « modeAction ») par leur nom.
	// Renvoie les valeurs par chemin de l'editeur (ex. "modes.eco" => 123).
	public static function importerThermostat($_id) {
		$thermostat = eqLogic::byId(intval($_id));
		if (!is_object($thermostat)) {
			throw new Exception(__('Équipement introuvable', __FILE__) . ' : ' . $_id);
		}
		if ($thermostat->getEqType_name() != 'thermostat') {
			throw new Exception(__('Choisissez un équipement du plugin Thermostat', __FILE__) . ' (' . $thermostat->getHumanName() . ')');
		}
		$champs = array('nomAffiche' => $thermostat->getName());
		$parLogicalId = array(
			'temperature' => 'temperatureAmbianteInfo',
			'order' => 'consigneInfo',
			'thermostat' => 'consigneAction',
			'mode' => 'modeInfo',
			'status' => 'statutInfo',
			'power' => 'puissanceInfo',
			'temperature_outdoor' => 'temperatureExterieureInfo',
			'off' => 'modes.off',
		);
		foreach ($parLogicalId as $logicalId => $chemin) {
			$cmd = $thermostat->getCmd(null, $logicalId);
			if (is_object($cmd)) {
				$champs[$chemin] = intval($cmd->getId());
			}
		}
		foreach (array('order_min' => 'consigneMin', 'order_max' => 'consigneMax') as $cle => $chemin) {
			$valeur = $thermostat->getConfiguration($cle, '');
			if (is_numeric($valeur)) {
				$champs[$chemin] = floatval($valeur);
			}
		}
		// Modes du thermostat : rapproches par leur nom (sans accents ni casse).
		$synonymes = array(
			'confort' => 'confort', 'comfort' => 'confort',
			'eco' => 'eco', 'economie' => 'eco', 'economique' => 'eco',
			'nuit' => 'nuit', 'night' => 'nuit',
			'vacances' => 'vacances', 'hors gel' => 'vacances', 'hors-gel' => 'vacances', 'horsgel' => 'vacances', 'absence' => 'vacances', 'absent' => 'vacances',
		);
		$autresModes = array();
		foreach ($thermostat->getCmd('action', 'modeAction', null, true) as $cmd) {
			// Accents retires sans iconv (son resultat depend de la locale du serveur).
			$nom = strtolower(trim(preg_replace('/&([a-z])[a-z0-9]+;/i', '$1', htmlentities($cmd->getName(), ENT_QUOTES, 'UTF-8'))));
			if (isset($synonymes[$nom]) && !isset($champs['modes.' . $synonymes[$nom]])) {
				$champs['modes.' . $synonymes[$nom]] = intval($cmd->getId());
			} else {
				$autresModes[] = $cmd->getName();
			}
		}
		// Un equipement planningThermo pilote ce thermostat : propose sa page Planning.
		$plannings = array();
		foreach (self::listePlanningsThermo() as $p) {
			if ($p['thermostat'] == intval($thermostat->getId()) && $p['actif']) {
				$plannings[] = $p['id'];
			}
		}
		if (count($plannings) == 1) {
			$champs['planning.equipement'] = $plannings[0];
		}
		$attendus = array('temperatureAmbianteInfo', 'consigneInfo', 'consigneAction', 'modeInfo', 'statutInfo', 'modes.confort', 'modes.eco', 'modes.nuit', 'modes.vacances', 'modes.off');
		$manquants = array();
		foreach ($attendus as $chemin) {
			if (!isset($champs[$chemin])) {
				$manquants[] = $chemin;
			}
		}
		return array('champs' => $champs, 'manquants' => $manquants, 'autresModes' => $autresModes);
	}

	public static function cronDaily() {
		self::verifierMisesAJour();
	}

	// Avant une mise a jour : si GitHub publie un firmware plus recent que
	// celui depose dans Jeedom (ou si aucun n'est depose), on le recupere.
	// Un firmware depose a la main plus recent (mode avance) est conserve.
	// GitHub injoignable : on continue avec le firmware deja depose, s'il y en a un.
	public static function recupererFirmwareSiPlusRecent() {
		$depose = self::infoFirmware();
		try {
			$release = self::derniereReleaseGithub();
		} catch (Exception $e) {
			if ($depose === null) {
				throw $e;
			}
			log::add(__CLASS__, 'warning', __('Vérification GitHub impossible, envoi du firmware déjà déposé', __FILE__) . ' (' . $depose['version'] . ') : ' . $e->getMessage());
			return;
		}
		$version = preg_replace('/^[^0-9]*/', '', $release['tag']);
		if ($depose === null || version_compare($version, $depose['version'], '>')) {
			self::telechargerFirmwareGithub();
		}
	}

	// Demande au bouton de telecharger le firmware depose (message non retenu).
	// $_verifierGithub : recupere d'abord la derniere release si elle est plus
	// recente (plugin 1.8) ; false quand l'appelant vient de le faire.
	public function lancerMajFirmware($_verifierGithub = true) {
		if ($this->getLogicalId() == '') {
			throw new Exception(__('Renseignez le nom du bouton', __FILE__));
		}
		if ($_verifierGithub) {
			self::recupererFirmwareSiPlusRecent();
		}
		$info = self::infoFirmware();
		if ($info === null) {
			throw new Exception(__('Aucun firmware déposé : envoyez d\'abord un firmware.bin depuis la page du plugin', __FILE__));
		}
		$base = network::getNetworkAccess('internal');
		if (strpos($base, 'http://') !== 0) {
			throw new Exception(__('L\'adresse interne de Jeedom doit être en http:// (Réglages > Système > Configuration > Réseaux)', __FILE__) . ' : ' . $base);
		}
		// Le dossier data/ est interdit par Apache (403) : le fichier est servi
		// par core/php/firmware.php, protege par la cle API du plugin.
		// Jeton a usage unique (valable 15 min) plutot que la cle API du plugin :
		// le message MQTT peut etre lu par tout client du broker.
		$jeton = config::genKey(32);
		$jetons = config::byKey('ota_jetons', __CLASS__, array());
		if (!is_array($jetons)) {
			$jetons = array();
		}
		foreach ($jetons as $j => $expire) {
			if ($expire < time()) {
				unset($jetons[$j]);
			}
		}
		$jetons[$jeton] = time() + 900;
		config::save('ota_jetons', $jetons, __CLASS__);
		$url = rtrim($base, '/') . '/plugins/m5dial/core/php/firmware.php?jeton=' . $jeton;
		$message = json_encode(array('url' => $url, 'version' => $info['version']), JSON_UNESCAPED_SLASHES);
		mqtt2::publish(self::TOPIC_RACINE . '/' . $this->getLogicalId() . '/ota', $message, array('retain' => false, 'qos' => 1));
		$this->checkAndUpdateCmd('maj_etat', __('demandée', __FILE__) . ' (' . $info['version'] . ')');
		log::add(__CLASS__, 'info', $this->getHumanName() . ' ' . __('mise à jour demandée vers', __FILE__) . ' ' . $info['version']);
	}

	/* ---------------------------------------------------------------- */
	/* Cycle de vie de l'equipement                                      */
	/* ---------------------------------------------------------------- */

	// Image des vignettes : le bouton rond (l'icone du plugin, au format du
	// Market, est reservee a la liste des plugins).
	public function getImage() {
		return 'plugins/m5dial/desktop/images/bouton.png';
	}

	public function preSave() {
		if ($this->getLogicalId() != '') {
			$autre = self::byLogicalId($this->getLogicalId(), __CLASS__);
			if (is_object($autre) && $autre->getId() != $this->getId()) {
				throw new Exception(__('Un autre équipement utilise déjà ce nom de bouton', __FILE__) . ' : ' . $this->getLogicalId());
			}
		}
		// Toujours stocker la configuration sous forme de texte lisible (et non
		// du tableau produit par Jeedom), pour l'afficher telle quelle.
		$config = self::decoderConfig($this->getConfiguration('configJson', ''));
		$this->setConfiguration('configJson', ($config === null) ? '' : json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
	}

	// Cree les commandes manquantes (aussi appelee apres une mise a jour du plugin).
	public function postSave() {
		$ordre = 0;
		foreach (self::$_commandes as $logicalId => $def) {
			$cmd = $this->getCmd(null, $logicalId);
			if (!is_object($cmd)) {
				$cmd = new m5dialCmd();
				$cmd->setLogicalId($logicalId);
				$cmd->setEqLogic_id($this->getId());
				$cmd->setName(__($def[0], __FILE__));
				$cmd->setType($def[1]);
				$cmd->setSubType($def[2]);
				$cmd->setUnite($def[3]);
				$cmd->setIsHistorized($def[4]);
				$cmd->setOrder($ordre);
				$cmd->save();
			}
			$ordre++;
		}
	}
}

class m5dialCmd extends cmd {

	public function dontRemoveCmd() {
		return true;
	}

	public function execute($_options = array()) {
		$eqLogic = $this->getEqLogic();
		switch ($this->getLogicalId()) {
			case 'envoyer_config':
				$eqLogic->envoyerConfiguration();
				break;
			case 'config_locale':
				$eqLogic->revenirConfigurationLocale();
				break;
			case 'maj_firmware':
				$eqLogic->lancerMajFirmware();
				break;
		}
	}
}
