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

use pocketmine\Player;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\network\protocol\MobEquipmentPacket;
use pocketmine\event\entity\EntityRegainHealthEvent;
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
use pocketmine\entity\goals\WitchThrowPotionGoal;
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

class Witch extends Monster{
	public $width = 0.6;
	public $height = 1.95;
	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Witch ctor (Ghidra)
		$goals->addGoal(1, new FloatGoal($this));
		$goals->addGoal(2, new WitchThrowPotionGoal($this, 1.0, 60, 60, 10.0));
		$goals->addGoal(2, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(3, new LookAtPlayerGoal($this, 8.0, 0.02));
		$goals->addGoal(3, new RandomLookAroundGoal($this));

		$targets->addGoal(1, new HurtByTargetGoal($this, false));
		$targets->addGoal(2, new NearestAttackableTargetGoal($this, Player::class, 16.0, 0, true, false));
	}

	const NETWORK_ID = 45;

	/*
	 * -----------------------------------------------------------------
	 * The drink mechanic (Witch::setUsingItem / isUsingItem, Ghidra
	 * 0x00512f20 / 0x00512f64): drinking lasts 32 ticks (Java 1.8:
	 * the held potion's maxItemUseDuration) and applies the effect
	 * at the end. The drink itself is announced with EntityEvent 29
	 * (DRINK_POTION - mob.witch.drink on 0.14/0.15, the drinking
	 * animation on later clients).
	 *
	 * The drink decision (Java 1.8 EntityWitch.onLivingUpdate /
	 * the vanilla behaviour pack's behavior.drink_potion):
	 *   underwater, no water breathing  -> 15% drink Water Breathing
	 *   on fire                         -> 15% drink Fire Resistance
	 *   missing health                  ->  5% drink Instant Health
	 *   has a target, no speed effect    -> 25% drink Swiftness
	 */
	/** @var bool */
	private $drinkingPotion = false;
	/** @var int */
	private $potionUseTimer = 0;
	/** @var int|null effect id the current drink applies */
	private $drinkEffectId = null;

	/*
	 * The held potion (Java EntityWitch swaps setCurrentItemOrArmor(0,
	 * potion) in and out): the witch visibly holds the drink while
	 * chugging it and the splash potion while throwing - the item rides
	 * a MobEquipmentPacket, which the humanoid renderers draw in the
	 * hand.
	 */
	/** @var \pocketmine\item\Item|null */
	private $heldPotion = null;
	/** @var int auto-clear ticks for the thrown-potion hold */
	private $heldPotionTicks = 0;

	/**
	 * The drink's potion item meta (Java: the held item carries the
	 * same effect the potion applies).
	 *
	 * @param int $effectId
	 *
	 * @return int
	 */
	private static function potionMetaFor($effectId){
		switch($effectId){
			case Effect::SPEED:           return \pocketmine\item\Potion::SWIFTNESS;      //14
			case Effect::WATER_BREATHING: return \pocketmine\item\Potion::WATER_BREATHING; //19
			case Effect::FIRE_RESISTANCE: return \pocketmine\item\Potion::FIRE_RESISTANCE; //12
			case Effect::HEALING:         return \pocketmine\item\Potion::HEALING;       //21
		}
		return \pocketmine\item\Potion::AWKWARD;
	}

	/**
	 * @param int|null $meta potion meta, or null to empty the hand
	 * @param bool    $splash
	 */
	public function setHeldPotion($meta, $splash = false){
		if($meta === null){
			$this->heldPotion = null;
		}else{
			$this->heldPotion = \pocketmine\item\Item::get($splash ? 438 : 373, (int) $meta, 1);
		}
		$this->heldPotionTicks = 0;

		if(count($this->hasSpawned) === 0){
			return;
		}
		foreach($this->hasSpawned as $player){
			$this->sendHeldPotion($player);
		}
	}

	/**
	 * @param Player $player
	 */
	private function sendHeldPotion(Player $player){
		$pk = new MobEquipmentPacket();
		$pk->eid = $this->getId();
		$pk->item = $this->heldPotion !== null ? $this->heldPotion : \pocketmine\item\Item::get(0, 0, 0);
		$pk->slot = 0;
		$pk->selectedSlot = 0;
		$player->dataPacket($pk);
	}

	public function aiStep(){
		if($this->drinkingPotion){
			if(--$this->potionUseTimer <= 0){
				$this->drinkingPotion = false;
				$this->potionUseTimer = 0;

				//Java applies the held potion's effect list
				switch($this->drinkEffectId){
					case Effect::HEALING:
						$this->heal(8, new EntityRegainHealthEvent($this, 8, EntityRegainHealthEvent::CAUSE_EATING));
						break;
					case Effect::WATER_BREATHING:
						$this->addEffect(Effect::getEffect(Effect::WATER_BREATHING)->setDuration(3600));
						break;
					case Effect::FIRE_RESISTANCE:
						$this->addEffect(Effect::getEffect(Effect::FIRE_RESISTANCE)->setDuration(3600));
						break;
					case Effect::SPEED:
						$this->addEffect(Effect::getEffect(Effect::SPEED)->setDuration(3600));
						break;
				}
				$this->drinkEffectId = null;

				//the bottle goes off the hand with the drink
				$this->setHeldPotion(null);
			}
		}else{
			$effect = null;
			if($this->isInsideOfWater() and !$this->hasEffect(Effect::WATER_BREATHING) and mt_rand(0, 99) < 15){
				$effect = Effect::WATER_BREATHING;
			}elseif($this->isOnFire() > 0 and mt_rand(0, 99) < 15){
				$effect = Effect::FIRE_RESISTANCE;
			}elseif($this->getHealth() < $this->getMaxHealth() and mt_rand(0, 99) < 5){
				$effect = Effect::HEALING;
			}elseif($this->getTarget() !== null and !$this->hasEffect(Effect::SPEED) and mt_rand(0, 99) < 25){
				$effect = Effect::SPEED;
			}

			if($effect !== null){
				$this->drinkingPotion = true;
				$this->drinkEffectId = $effect;
				$this->potionUseTimer = 32;
				//the drink comes up in the hand (Java EntityWitch:
				//setCurrentItemOrArmor(0, new ItemStack(potion, 1, meta)))
				$this->setHeldPotion(self::potionMetaFor($effect));
				$this->broadcastEntityEvent(EntityEventPacket::DRINK_POTION);
			}

			//a thrown-potion hold wears off on its own
			if($this->heldPotion !== null and !$this->drinkingPotion and ++$this->heldPotionTicks > 60){
				$this->setHeldPotion(null);
			}
		}

		parent::aiStep();
	}

	public function isDrinkingPotion(){
		return $this->drinkingPotion;
	}

	/**
	 * Witch::performRangedAttack tail: broadcastEntityEvent 0x1e
	 * (THROW_POTION) to every viewer. Lives on the Witch because
	 * hasSpawned is protected - the goal cannot reach it.
	 */
	public function broadcastThrowPotionEvent(){
		$this->broadcastEntityEvent(EntityEventPacket::THROW_POTION);
	}

	/**
	 * EntityEvent to every viewer (Witch::handleEntityEvent plays
	 * the mob.witch.* sounds; 0.14.3 uses the same event numbers
	 * as every later wire).
	 *
	 * @param int $event
	 */
	private function broadcastEntityEvent($event){
		if(count($this->hasSpawned) === 0){
			return;
		}
		$pk = new EntityEventPacket();
		$pk->eid = $this->getId();
		$pk->event = $event;
		foreach($this->hasSpawned as $player){
			$player->dataPacket($pk);
		}
	}

	/*
	 * Witch::getEyeHeight in the vanilla engine is a fixed 1.62
	 * (decompile: return 1.62f), overriding the generic height * 0.85.
	 */
	public function getVanillaEyeHeight(){
		return 1.62;
	}

	public $dropExp = [5, 5];
	
	public function getName() : string{
		return "Witch";
	}
	
	public function initEntity(){
		$this->setMaxHealth(26);
		parent::initEntity();
	}
	
	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Witch::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$player->dataPacket($pk);
		parent::spawnTo($player);

		//a held potion survives new viewers (the hand re-renders it)
		if($this->heldPotion !== null){
			$this->sendHeldPotion($player);
		}
	}
	
	public function getDrops(){
		//TODO
		return [];
	}
}