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

use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;
use pocketmine\math\Vector3;
use pocketmine\block\Block as BlockBlock;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\level\particle\PortalParticle;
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

class Enderman extends Monster{
	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// EnderMan ctor (Ghidra)
		$goals->addGoal(0, new FloatGoal($this));
		$goals->addGoal(2, new MeleeAttackGoal($this, 1.0, false, Player::class));
		$goals->addGoal(7, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(8, new RandomLookAroundGoal($this));
		$goals->addGoal(10, new EndermanTakeBlockGoal($this));
		$goals->addGoal(11, new EndermanLeaveBlockGoal($this));

		/*
		 * EndermanLookForPlayerGoal belongs on the TARGET selector at
		 * priority 1 (EnderMan ctor: targets.addGoal(1, ...) - it was
		 * sitting on the goal selector at priority 8 here). Its stop()
		 * clears the attack target, and a goal-selector stop mid-pass
		 * (after MeleeAttackGoal's canUse(), before its start()) made
		 * start() dereference a null target ("Trying to get property of
		 * non-object", MeleeAttackGoal line 83). On the target selector
		 * it ticks fully before the goal selector each tick.
		 */
		$targets->addGoal(1, new EndermanLookForPlayerGoal($this));
		$targets->addGoal(2, new HurtByTargetGoal($this, false));
	}

	const NETWORK_ID = 38;

	/*
	 * EnderMan::_setCreepy writes synched data key 0x12 (18 decimal) -
	 * the angry/screaming state. (Key 24 was wrong: that is the 0.16+
	 * generic key the ANGRY flag folds from, but the 0.14/0.15 client
	 * reads the creepy state from key 18.)
	 */
	const DATA_CREEPY = 18;

	public $width = 0.6;
	public $length = 0.9;
	public $height = 2.9;

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.3;

	public $dropExp = [5, 5];

	public function getName() : string{
		return "Enderman";
	}

	public function initEntity(){
		parent::initEntity();
		$this->setDataProperty(self::DATA_CREEPY, self::DATA_TYPE_BYTE, 0);
	}

	/**
	 * EnderMan::_setCreepy (synched data 0x12 = key 18): the "screaming"
	 * state - open mouth, shaking arms, red-violet eyes. On 0.14/0.15
	 * it is the enderman-specific key 18 byte; on 0.16+ it folds into
	 * DATA_FLAGS as the ANGRY bit (21 on 0.16/1.0, 24 on 1.1 - the
	 * writeMetadata16 flag-bit shift handles the 1.1 renumbering).
	 *
	 * @param bool $creepy
	 */
	public function setCreepy($creepy){
		$this->setDataProperty(self::DATA_CREEPY, self::DATA_TYPE_BYTE, $creepy ? 1 : 0);
	}

	public function isCreepy(){
		return $this->getDataProperty(self::DATA_CREEPY) > 0;
	}

	/**
	 * Endermen hate water: swimming or standing in the rain burns
	 * them (1 drowning damage per tick, the same rule the blaze uses)
	 * and sends them blinking somewhere dry.
	 */
	public function aiStep(){
		if($this->isInWaterOrRain()){
			$this->attack(1, new EntityDamageEvent($this, EntityDamageEvent::CAUSE_DROWNING, 1));
		}

		parent::aiStep();
	}

	/**
	 * EnderMan::hurt (addr 0x0054ccb0):
	 *  - projectiles NEVER land - the enderman blinks away (up to 64
	 *    teleport attempts) and takes no damage at all;
	 *  - damage with no attacker to face (the rain drowning above)
	 *    makes it blink away 9 times out of 10.
	 *
	 * @param float             $damage
	 * @param EntityDamageEvent $source
	 */
	public function attack($damage, EntityDamageEvent $source){
		if($this->isAlive() and $source->getCause() === EntityDamageEvent::CAUSE_PROJECTILE){
			$this->teleportRandomly(64);
			$source->setCancelled();
		}

		parent::attack($damage, $source);

		if($this->isAlive() and !$source->isCancelled() and !($source instanceof EntityDamageByEntityEvent)
				and mt_rand(0, 9) !== 0){
			$this->teleportRandomly(1);
		}
	}

	/**
	 * EnderMan::_teleport() (addr 0x0054c9a0) - pick a random target up
	 * to 16 blocks out horizontally and +-16 vertically
	 * ((rand & 0x1f) - 16 on the y axis, (rand-0.5)*32 on x/z), then
	 * hand it to _teleport(Vec3) which scans the target column down for
	 * the first solid block, drops the enderman on top of it and
	 * rejects spots that are inside liquids or colliding blocks.
	 *
	 * @param int $attempts
	 *
	 * @return bool
	 */
	public function teleportRandomly($attempts = 1){
		for($try = 0; $try < $attempts; ++$try){
			$x = $this->x + (mt_rand() / mt_getrandmax() - 0.5) * 32.0;
			$z = $this->z + (mt_rand() / mt_getrandmax() - 0.5) * 32.0;
			$y = $this->y + (mt_rand(0, 31) - 16);

			if($this->teleportToColumn($x, $y, $z)){
				return true;
			}
		}

		return false;
	}

	/**
	 * EnderMan::_teleport(Vec3 const&) (addr 0x0054c598) - the target
	 * column scan. Only loaded chunks (BlockSource::hasChunksAt), the
	 * first solid block below the wanted height becomes the floor, and
	 * the landing spot must not intersect blocks or liquids
	 * (fetchAABBs empty + containsAnyLiquid in the listing).
	 *
	 * @param float $x
	 * @param float $y
	 * @param float $z
	 *
	 * @return bool
	 */
	private function teleportToColumn($x, $y, $z){
		$level = $this->level;
		$bx = (int) floor($x);
		$bz = (int) floor($z);

		if(!$level->isChunkLoaded($bx >> 4, $bz >> 4)){
			return false;
		}

		for($blockY = (int) floor($y); $blockY > (int) floor($y) - 33 and $blockY > 0; $blockY--){
			$below = $level->getBlockIdAt($bx, $blockY, $bz);
			if($below === 0 or $below === 8 or $below === 9 or $below === 10 or $below === 11){
				continue; //air or liquid - keep scanning down
			}
			if(!BlockBlock::get($below)->isSolid()){
				continue;
			}

			$feetY = $blockY + 1;
			$feet = $level->getBlockIdAt($bx, $feetY, $bz);
			$head = $level->getBlockIdAt($bx, $feetY + 1, $bz);

			if($feet !== 0 and BlockBlock::get($feet)->isSolid()){
				return false; //inside a block - vanilla restores the position
			}
			if($head !== 0 and BlockBlock::get($head)->isSolid()){
				return false;
			}
			if($feet === 8 or $feet === 9 or $feet === 10 or $feet === 11){
				continue; //containsAnyLiquid - try deeper
			}

			$this->setPosition(new Vector3($x, $feetY, $z));
			$this->motionX = $this->motionY = $this->motionZ = 0;
			$this->fallDistance = 0;
			if($this->navigation !== null){
				$this->navigation->stop();
			}

			$this->teleportEffects();
			return true;
		}

		return false;
	}

	/**
	 * The portal particle burst + teleport sound of the vanilla blink.
	 */
	private function teleportEffects(){
		$level = $this->getLevel();

		for($i = 0; $i < 16; ++$i){
			$level->addParticle(new PortalParticle(new Vector3(
				$this->x + (mt_rand(0, 1000) / 1000 - 0.5) * 1.2,
				$this->y + mt_rand(0, 1000) / 1000 * 2.5,
				$this->z + (mt_rand(0, 1000) / 1000 - 0.5) * 1.2
			)));
		}

		$level->addSound(new \pocketmine\level\sound\EndermanTeleportSound(new Vector3($this->x, $this->y + 1, $this->z)));
	}
	
	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Enderman::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$pk->metadataContext = 'enderman';
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}
}