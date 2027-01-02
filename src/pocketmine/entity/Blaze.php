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
 * it under the terms of the GNU General Public License as published by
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
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\item\Item as ItemItem;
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

class Blaze extends Monster{
	/*
	 * Blaze synched key 0x10 (16) bit 0 - the "charged" burning
	 * aura. Blaze::setCharged (Ghidra) writes the byte's bit 0; the
	 * metadata writer maps it: raw key 16 on 0.14/0.15,
	 * DATA_FLAG_CHARGED (23, +3 to 26 on the 1.1 wire) on 0.16+.
	 */
	const DATA_CHARGED = 16;

	/** @var bool the charged aura state (Blaze+0x131) */
	private $charged = false;

	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Blaze ctor (Ghidra): ranged fire + wander
		$goals->addGoal(1, new FloatGoal($this));
		/*
		 * The vanilla cadence (Blaze::checkHurtTarget): a 60-tick
		 * charge-up with the burning aura on, then THREE
		 * SmallFireballs 6 ticks apart, then a ~100-tick reload -
		 * the rapid burst players remember from nether fortresses.
		 * Attacks within 30 blocks (the decompile's shot gate).
		 */
		$goals->addGoal(3, new \pocketmine\entity\goals\BlazeFireballAttackGoal($this, 1.0, 30.0));
		$goals->addGoal(5, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(6, new LookAtPlayerGoal($this, 8.0, 0.02));
		$goals->addGoal(6, new RandomLookAroundGoal($this));

		$targets->addGoal(1, new HurtByTargetGoal($this, false));
		$targets->addGoal(2, new NearestAttackableTargetGoal($this, Player::class, 48.0, 0, true, false));
	}

	const NETWORK_ID = 43;

	/**
	 * Blaze::setCharged (addr 0x0055702c region): synched key 16
	 * bit 0. The 0.14-0.15 clients read the aura straight off the
	 * byte; 0.16+ fold it into DATA_FLAG_CHARGED.
	 *
	 * @param bool $charged
	 */
	public function setCharged($charged){
		$this->charged = (bool) $charged;
		$this->setDataProperty(self::DATA_CHARGED, self::DATA_TYPE_BYTE, $charged ? 1 : 0);
	}

	public function isCharged(){
		return $this->charged;
	}

	/**
	 * Blaze::aiStep (addr 0x0057a2f8): a blaze that is wet - swimming
	 * or out in the rain - takes 1 drowning damage EVERY tick
	 * (EntityDamageSource cause 9, hurt(..., 1) with no cooldown), so
	 * it dies within a second of rain catching it, exactly like
	 * vanilla. Fire resistance does not save it (the source is
	 * drowning, not fire).
	 */
	public function aiStep(){
		if($this->isInWaterOrRain()){
			$this->attack(1, new \pocketmine\event\entity\EntityDamageEvent($this,
				\pocketmine\event\entity\EntityDamageEvent::CAUSE_DROWNING, 1));
		}

		parent::aiStep();
	}

	public $width = 0.6;
	public $length = 0.9;
	public $height = 1.8;

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.23;

	public $dropExp = [10, 10];
	
	public function getName() : string{
		return "Blaze";
	}
	
	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = self::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$pk->metadataContext = 'blaze'; //key 16 = charged aura, folded on 0.16+
		$player->dataPacket($pk);
		parent::spawnTo($player);
	}

	public function getDrops(){
		$cause = $this->lastDamageCause;
		//Only drop when kill by player or dog(No add now.)
		if($cause instanceof EntityDamageByEntityEvent and $cause->getDamager() instanceof Player){
			$lootingL = $cause->getDamager()->getItemInHand()->getEnchantmentLevel(Enchantment::TYPE_WEAPON_LOOTING);
			$drops = array(ItemItem::get(ItemItem::BLAZE_ROD, 0, mt_rand(0, 1 + $lootingL)));
			return $drops;
		}
		return [];
	}
}