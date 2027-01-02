<?php

/*
 *
 *  _____   _____   __   _   _   _____  __    __  _____
 * /  ___| | ____| |  \ | | | | /  ___/ \ \  / / /  ___/
 * | |     | |__   |   \| | | | | |___   \ \/ /  | |___
 * | |  _  |  __|  | |\   | | | \___  \   \  /   \___  \
 * | |_| | | |___  | | \  | | |  ___| |   / /     ___| |
 * \_____/ |_____| |_|  \_| |_| /_____/  /_/     /_____/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author iTX Technologies
 * @link https://itxtech.org
 *
 */


namespace pocketmine\entity;

use pocketmine\event\entity\CreeperPowerEvent;
use pocketmine\event\entity\ExplosionPrimeEvent;
use pocketmine\level\Explosion;
use pocketmine\level\sound\FizzSound;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;
use pocketmine\entity\goals\AvoidMobTypeGoal;
use pocketmine\entity\goals\BegGoal;
use pocketmine\entity\goals\BreedGoal;
use pocketmine\entity\goals\BreakDoorGoal;
use pocketmine\entity\goals\DefendVillageTargetGoal;
use pocketmine\entity\goals\EatBlockGoal;
use pocketmine\entity\goals\EndermanLeaveBlockGoal;
use pocketmine\entity\goals\EndermanLookForPlayerGoal;
use pocketmine\entity\goals\EndermanTakeBlockGoal;
use pocketmine\entity\goals\FleeSunGoal;
use pocketmine\entity\goals\FloatGoal;
use pocketmine\entity\goals\FollowOwnerGoal;
use pocketmine\entity\goals\FollowParentGoal;
use pocketmine\entity\goals\HarvestFarmBlockGoal;
use pocketmine\entity\goals\HurtByTargetGoal;
use pocketmine\entity\goals\InteractGoal;
use pocketmine\entity\goals\LeapAtTargetGoal;
use pocketmine\entity\goals\LookAtPlayerGoal;
use pocketmine\entity\goals\MakeLoveGoal;
use pocketmine\entity\goals\MeleeAttackGoal;
use pocketmine\entity\goals\MountPathingGoal;
use pocketmine\entity\goals\MoveIndoorsGoal;
use pocketmine\entity\goals\MoveTowardsRestrictionGoal;
use pocketmine\entity\goals\MoveTowardsTargetGoal;
use pocketmine\entity\goals\MoveThroughVillageGoal;
use pocketmine\entity\goals\NearestAttackableTargetGoal;
use pocketmine\entity\goals\OcelotAttackGoal;
use pocketmine\entity\goals\OcelotSitOnBlockGoal;
use pocketmine\entity\goals\OfferFlowerGoal;
use pocketmine\entity\goals\OpenDoorGoal;
use pocketmine\entity\goals\OwnerHurtByTargetGoal;
use pocketmine\entity\goals\OwnerHurtTargetGoal;
use pocketmine\entity\goals\PanicGoal;
use pocketmine\entity\goals\PigZombieAngerTargetGoal;
use pocketmine\entity\goals\PigZombieHurtByOtherGoal;
use pocketmine\entity\goals\PlayGoal;
use pocketmine\entity\goals\RabbitPanicGoal;
use pocketmine\entity\goals\RaidGardenGoal;
use pocketmine\entity\goals\RandomLookAroundGoal;
use pocketmine\entity\goals\RandomStrollGoal;
use pocketmine\entity\goals\RangedAttackGoal;
use pocketmine\entity\goals\RestrictOpenDoorGoal;
use pocketmine\entity\goals\RestrictSunGoal;
use pocketmine\entity\goals\SilverfishMergeWithStoneGoal;
use pocketmine\entity\goals\SilverfishWakeUpFriendsGoal;
use pocketmine\entity\goals\SitGoal;
use pocketmine\entity\goals\SlimeAttackGoal;
use pocketmine\entity\goals\SlimeFloatGoal;
use pocketmine\entity\goals\SlimeKeepOnJumpingGoal;
use pocketmine\entity\goals\SlimeRandomDirectionGoal;
use pocketmine\entity\goals\SpiderAttackGoal;
use pocketmine\entity\goals\SpiderTargetGoal;
use pocketmine\entity\goals\SquidDiveGoal;
use pocketmine\entity\goals\SquidFleeGoal;
use pocketmine\entity\goals\SquidIdleGoal;
use pocketmine\entity\goals\SquidMoveAwayFromGroundGoal;
use pocketmine\entity\goals\SquidOutOfWaterGoal;
use pocketmine\entity\goals\SwellGoal;
use pocketmine\entity\goals\TemptGoal;

class Creeper extends Monster{
	public $width = 0.6;
	public $height = 1.7;
	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Creeper ctor (Ghidra) + Java 1.8 EntityCreeper
		$goals->addGoal(1, new FloatGoal($this));
		$goals->addGoal(2, new SwellGoal($this));
		// creepers flee ocelots/cats within 6 blocks (Java: 1.0 far / 1.2 near)
		$goals->addGoal(3, new AvoidMobTypeGoal($this, Ocelot::class, 6.0, 1.0, 1.2));
		$goals->addGoal(4, new MeleeAttackGoal($this, 1.25, false, Player::class));
		$goals->addGoal(5, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(6, new LookAtPlayerGoal($this, 8.0, 0.02));
		$goals->addGoal(6, new RandomLookAroundGoal($this));
		$goals->addGoal(7, new MoveTowardsRestrictionGoal($this, 1.0));

		$targets->addGoal(1, new NearestAttackableTargetGoal($this, Player::class, 16.0, 0, true, false));
		$targets->addGoal(2, new HurtByTargetGoal($this, false));
	}

	const NETWORK_ID = 33;

	const DATA_SWELL_DIRECTION = 16;
	const DATA_SWELL = 17;
	const DATA_SWELL_OLD = 18;
	const DATA_POWERED = 19;

	/** @var float vanilla explosion radius, doubled when powered */
	const EXPLOSION_RADIUS = 3.0;

	/** @var int Creeper::mFuseTime - fuse length in ticks */
	public $fuseTime = 30;
	/** @var int Creeper::mTimeSinceIgnited - current fuse charge */
	private $timeSinceIgnited = 0;
	/** @var int Creeper::mLastActiveTime (DATA_SWELL_OLD, 0x12) */
	private $lastActiveTime = 0;
	/** @var bool set while exploding so the corpse drops nothing */
	private $exploding = false;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Creeper";
	}

	/**
	 * Creeper::setSwellDir(int) - also synched as DATA_SWELL_DIRECTION
	 * (0x10): -1 idle, 1 swelling.
	 *
	 * @param int $dir
	 */
	public function setSwellDir($dir){
		parent::setSwellDir($dir);
		$this->setDataProperty(self::DATA_SWELL_DIRECTION, self::DATA_TYPE_INT, $this->swellDir);
	}

	/**
	 * Creeper fuse tick (Creeper::onUpdate in the 0.14.3 binary):
	 * the charge rises while the swell direction is positive and
	 * decays by 2 otherwise; at fuseTime the creeper explodes. The
	 * charge and its previous value are synched as DATA_SWELL (0x11)
	 * and DATA_SWELL_OLD (0x12) every tick - the client renders the
	 * swelling (white flash + growing model) from them.
	 */
	protected function swellTick(){
		$this->lastActiveTime = $this->timeSinceIgnited;

		if($this->swellDir > 0){
			if($this->timeSinceIgnited === 0){
				// the hiss when the fuse starts (random.fuse)
				$this->level->addSound(new FizzSound($this));
			}
			$this->timeSinceIgnited++;
		}else{
			$this->timeSinceIgnited -= 2;
		}

		if($this->timeSinceIgnited < 0){
			$this->timeSinceIgnited = 0;
		}

		$this->setDataProperty(self::DATA_SWELL, self::DATA_TYPE_INT, $this->timeSinceIgnited);
		$this->setDataProperty(self::DATA_SWELL_OLD, self::DATA_TYPE_INT, $this->lastActiveTime);

		/*
		 * 1.0+ swell rendering: DATA_FLAG_IGNITED (input key 21, folded
		 * into the flags by Binary::writeMetadata16 on 0.16+) plus the
		 * remaining fuse (input key 22 -> DATA_FUSE_LENGTH 56 on 1.0+).
		 * The 0.14/0.15 writer drops both inputs - those clients render
		 * the swell from keys 16/17/18 above.
		 */
		$this->setDataProperty(21, self::DATA_TYPE_BYTE, $this->timeSinceIgnited > 0 ? 1 : 0);
		$this->setDataProperty(22, self::DATA_TYPE_INT, $this->fuseTime - $this->timeSinceIgnited);

		/*
		 * The swollen model: the creeper inflates as the fuse burns
		 * (Java EntityCreeperRender: 1.0 + swell/fuse * 0.5). Sent as
		 * DATA_SCALE on 0.16+; the legacy writer drops key 39 - the
		 * 0.14/0.15 clients render the swelling from the swell keys.
		 */
		$f = $this->timeSinceIgnited / max(1, $this->fuseTime);
		$this->setDataProperty(39, self::DATA_TYPE_FLOAT, 1.0 + $f * 0.5);

		if($this->timeSinceIgnited >= $this->fuseTime){
			$this->explodeCreeper();
		}
	}

	/**
	 * Creeper::explode (0.14.3): force 3, doubled when charged, and the
	 * creeper itself leaves no drops.
	 */
	public function explodeCreeper(){
		if($this->exploding or $this->closed){
			return;
		}
		$this->exploding = true;

		$force = $this->isPowered() ? self::EXPLOSION_RADIUS * 2 : self::EXPLOSION_RADIUS;

		$this->server->getPluginManager()->callEvent($ev = new ExplosionPrimeEvent($this, $force, true));

		if(!$ev->isCancelled()){
			$explosion = new Explosion($this, $ev->getForce(), $this, $ev->dropItem());
			if($ev->isBlockBreaking()){
				$explosion->explodeA();
			}
			$explosion->explodeB();
		}

		$this->kill();
	}

	public function getDrops(){
		if($this->exploding){
			return [];
		}
		return parent::getDrops();
	}

	public function initEntity(){
		parent::initEntity();

		if(!isset($this->namedtag->powered)){
			$this->setPowered(false);
		}
		$this->setDataProperty(self::DATA_POWERED, self::DATA_TYPE_BYTE, $this->isPowered() ? 1 : 0);

		// initial swell state, so the client sees the keys at spawn
		$this->setDataProperty(self::DATA_SWELL_DIRECTION, self::DATA_TYPE_INT, -1);
		$this->setDataProperty(self::DATA_SWELL, self::DATA_TYPE_INT, 0);
		$this->setDataProperty(self::DATA_SWELL_OLD, self::DATA_TYPE_INT, 0);

		// 1.0+ swell state (see swellTick): ignited flag + fuse length
		$this->setDataProperty(21, self::DATA_TYPE_BYTE, 0);
		$this->setDataProperty(22, self::DATA_TYPE_INT, $this->fuseTime);
	}

	public function setPowered(bool $powered, Lightning $lightning = null){
		if($lightning != null){
			$powered = true;
			$cause = CreeperPowerEvent::CAUSE_LIGHTNING;
		}else $cause = $powered ? CreeperPowerEvent::CAUSE_SET_ON : CreeperPowerEvent::CAUSE_SET_OFF;

		$this->getLevel()->getServer()->getPluginManager()->callEvent($ev = new CreeperPowerEvent($this, $lightning, $cause));

		if(!$ev->isCancelled()){
			$this->namedtag->powered = new ByteTag("powered", $powered ? 1 : 0);
			$this->setDataProperty(self::DATA_POWERED, self::DATA_TYPE_BYTE, $powered ? 1 : 0);
		}
	}

	public function isPowered() : bool{
		return $this->namedtag["powered"] == 0 ? false : true;
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Creeper::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$pk->metadataContext = 'creeper';
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}
}