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
use pocketmine\network\protocol\EntityEventPacket;
use pocketmine\Player;
use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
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

class Wolf extends Animal{
	/** @var \pocketmine\entity\goals\SitGoal|null kept for toggleSit() */
	protected $sitGoal = null;

	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Wolf ctor + setTame (Ghidra)
		$goals->addGoal(1, new FloatGoal($this));
		$goals->addGoal(2, new MountPathingGoal($this, 1.25, false, true));
		$goals->addGoal(3, new BreedGoal($this, 1.0));
		$goals->addGoal(4, new LeapAtTargetGoal($this, 0.4, true));
		/*
		 * Chase and follow run at a sprint (1.2 is a walk - the tamed
		 * dog lagged hopelessly behind its owner). 1.5/2.0 x 0.3 x 0.35
		 * = 3.2/4.2 blocks per second, keeping pace with a walking
		 * player and visibly putting the model in its run pose.
		 */
		$goals->addGoal(5, new MeleeAttackGoal($this, 1.5, true, Player::class));
		$goals->addGoal(6, new FollowOwnerGoal($this, 2.0, 10.0, 2.0));
		$goals->addGoal(7, new BegGoal($this, 8.0));
		$goals->addGoal(8, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(9, $this->sitGoal = new SitGoal($this));
		$goals->addGoal(10, new LookAtPlayerGoal($this, 8.0, 0.02));
		$goals->addGoal(10, new RandomLookAroundGoal($this));

		$targets->addGoal(1, new OwnerHurtByTargetGoal($this));
		$targets->addGoal(2, new OwnerHurtTargetGoal($this));
		$targets->addGoal(3, new HurtByTargetGoal($this, true));
		$targets->addGoal(4, new NearestAttackableTargetGoal($this, Sheep::class, 16.0, 0, false, false));
		$targets->addGoal(4, new NearestAttackableTargetGoal($this, Rabbit::class, 16.0, 0, false, false));
		/*
		 * The vanilla ctor's third hunt goal (Ghidra:
		 * NearestAttackableTargetGoal(0x10b22 = Skeleton, 16.0f,
		 * 200, mustSee=false) at priority 5): wild wolves HUNT
		 * SKELETONS on sight - that's the classic wolf-vs-skeleton
		 * grudge players expect.
		 */
		$targets->addGoal(5, new NearestAttackableTargetGoal($this, \pocketmine\entity\Skeleton::class, 16.0, 0, false, false));
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		parent::__construct($chunk, $nbt);

		/*
		 * Saved pets come back as pets: Tamed/Owner re-apply the synched
		 * flag bits. The sitting state re-arms in initAI (registerGoals
		 * only runs when the AI spins up, so $sitGoal does not exist yet).
		 */
		if($this->isTamed()){
			$this->setTamed(true);
			$ownerId = $this->getOwnerId();
			if($ownerId !== null){
				$this->setDataProperty(self::DATA_OWNER_EID, self::DATA_TYPE_LONG, $ownerId);
			}
			//re-apply the saved collar colour byte
			$this->setCollarColor($this->getCollarColor());
		}
	}

	protected function initAI(){
		parent::initAI();

		//a saved sitting pet keeps sitting after the reload
		if($this->isSitting() and $this->sitGoal !== null){
			$this->sitGoal->wantToSit(true);
		}
	}

	const NETWORK_ID = 14;

	/**
	 * The wolf's collar colour byte in the INPUT vocabulary: key 16.
	 * The wire mapping lives in Binary (context 'wolf'): key 20 on
	 * every generation - the 0.14-0.15 client reads its collar from
	 * the TamableAnimal synched key 0x14 (Wolf::getCollarColor is
	 * getInt8(0x14)), and the 0.16-1.1 clients kept that slot (key 3
	 * / DATA_COLOUR tints the WHOLE wolf body there, not the collar).
	 * The collar palette is the wool palette (0 white ... 14 red,
	 * 15 black); vanilla tames give a RED collar
	 * ("minecraft:on_tame_collar_color": 14).
	 */
	const DATA_COLLAR_COLOR = 16;
	const COLLAR_RED = 14;

	/**
	 * TamableAnimal state - owner id stored in the Owner tag and the
	 * DATA_OWNER_EID metadata, tamed/sitting in the Tamed/Sitting
	 * tags. Wire mapping (context 'wolf'/'ocelot' in Binary):
	 *  - 0.16/1.0/1.1: DATA_FLAG_TAMED (24, +3 on 1.1) +
	 *    DATA_FLAG_SITTING (20) + owner on generic key 5
	 *  - 0.14/0.15: the TamableAnimal per-entity keys - owner id on
	 *    key 17 (long; isTame() is owner != -1), sitting on key 14
	 *    bit 1, angry on key 14 bit 2
	 */
	public function isTamed() : bool{
		return isset($this->namedtag->Tamed) and ((int) $this->namedtag["Tamed"]) === 1;
	}

	public function setTamed(bool $tamed){
		$this->namedtag->Tamed = new \pocketmine\nbt\tag\ByteTag("Tamed", $tamed ? 1 : 0);
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_TAMED, $tamed, self::DATA_TYPE_LONG);

		//Wolf::tame puts the default red collar on (vanilla onTameCollarColor 14)
		if($tamed and !isset($this->namedtag->CollarColor)){
			$this->setCollarColor(self::COLLAR_RED);
		}
	}

	/**
	 * The collar colour, wool palette (0 white ... 14 red, 15 black).
	 *
	 * @return int
	 */
	public function getCollarColor() : int{
		return isset($this->namedtag->CollarColor) ? (int) $this->namedtag["CollarColor"] : self::COLLAR_RED;
	}

	/**
	 * @param int $color wool-palette colour 0-15
	 */
	public function setCollarColor(int $color){
		$this->namedtag->CollarColor = new \pocketmine\nbt\tag\ByteTag("CollarColor", $color);
		$this->setDataProperty(self::DATA_COLLAR_COLOR, self::DATA_TYPE_BYTE, $color);
	}

	public function isSitting() : bool{
		return isset($this->namedtag->Sitting) and ((int) $this->namedtag["Sitting"]) === 1;
	}

	public function setSitting(bool $sitting){
		$this->namedtag->Sitting = new \pocketmine\nbt\tag\ByteTag("Sitting", $sitting ? 1 : 0);
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_SITTING, $sitting, self::DATA_TYPE_LONG);
	}

	/**
	 * @return int|null owner entity id
	 */
	public function getOwnerId(){
		return isset($this->namedtag->Owner) ? (int) $this->namedtag["Owner"] : null;
	}

	public function setOwnerId($id){
		$this->namedtag->Owner = new \pocketmine\nbt\tag\LongTag("Owner", $id);
		$this->setDataProperty(self::DATA_OWNER_EID, self::DATA_TYPE_LONG, $id);
	}

	/**
	 * The player's UUID - the only owner identity that survives a
	 * relog (entity ids are reassigned every session, which used to
	 * orphan pets: the follow/sit goals could not find their owner).
	 *
	 * @param \pocketmine\utils\UUID|null $uuid
	 */
	public function setOwnerUUID($uuid){
		if($uuid !== null){
			$this->namedtag->OwnerUUID = new \pocketmine\nbt\tag\StringTag("OwnerUUID", $uuid->toString());
		}else{
			unset($this->namedtag->OwnerUUID);
		}
	}

	/**
	 * @return string|null
	 */
	public function getOwnerUUIDString(){
		return isset($this->namedtag->OwnerUUID) ? (string) $this->namedtag["OwnerUUID"] : null;
	}

	/**
	 * @return Player|null
	 */
	public function getOwner(){
		//UUID first (stable across relogs), then the same-session id
		$uuid = $this->getOwnerUUIDString();
		if($uuid !== null){
			foreach($this->level->getPlayers() as $player){
				if($player->getUniqueId()->toString() === $uuid){
					return $player;
				}
			}
			return null;
		}
		$id = $this->getOwnerId();
		if($id === null){
			return null;
		}
		foreach($this->level->getPlayers() as $player){
			if($player->getId() === $id){
				return $player;
			}
		}
		return null;
	}

	/** @var bool Wolf::isWet (Mob+0xd3c) - in water or out in the rain */
	private $wolfWet = false;

	/**
	 * The shake-off-water animation. The 0.14.3 client plays it on
	 * EntityEvent 8 (Wolf::handleEntityEvent addr 0x0052a348 sets the
	 * "shaking" byte at Mob+0xd3d and resets the roll timers): while
	 * the wolf is wet the client tints it darker (Wolf::getWetShade),
	 * and once it is dry again and back on solid ground the vanilla
	 * engine tells every viewer to shake - getting out of water or the
	 * rain stopping. The client cannot know this from positions alone,
	 * so the server drives it.
	 */
	public function aiStep(){
		/*
		 * A target that died must drop the ANGRY state at once.
		 * Creature::getTarget() already LIES about dead targets (it
		 * returns null but keeps $attackTarget), so nothing ever called
		 * setTarget(null) again - the wolf that killed its prey stayed
		 * angry until something else happened to re-sync the flag.
		 */
		$target = $this->attackTarget; //the raw reference, not getTarget()
		if($target !== null and ($target->closed or !$target->isAlive())){
			$this->setTarget(null);
		}

		$wet = $this->isInWaterOrRain();
		if(!$wet and $this->wolfWet and $this->onGround){
			$this->broadcastShake();
		}
		$this->wolfWet = $wet;

		parent::aiStep();
	}

	/**
	 * EntityEvent 8 (SHAKE_WET) to every viewer - the whole-body
	 * water-shake, plus a few splash droplets at the paws.
	 */
	private function broadcastShake(){
		if(count($this->hasSpawned) === 0){
			return;
		}

		$pk = new EntityEventPacket();
		$pk->eid = $this->getId();
		$pk->event = EntityEventPacket::SHAKE_WET;
		foreach($this->hasSpawned as $player){
			$player->dataPacket($pk);
		}

		$level = $this->getLevel();
		for($i = 0; $i < 4; ++$i){
			$level->addParticle(new \pocketmine\level\particle\SplashParticle(new \pocketmine\math\Vector3(
				$this->x + (mt_rand(0, 1000) / 1000 - 0.5) * $this->width * 2.5,
				$this->y + 0.1 + mt_rand(0, 1000) / 1000 * 0.3,
				$this->z + (mt_rand(0, 1000) / 1000 - 0.5) * $this->width * 2.5
			)));
		}
	}

	public function getBreedingFood(){
		//wolf breeding accepts any meat (Animal::isFoodItem in 0.14.3)
		return [
			ItemItem::RAW_PORKCHOP, ItemItem::COOKED_PORKCHOP,
			ItemItem::RAW_BEEF, ItemItem::STEAK,
			ItemItem::RAW_CHICKEN, ItemItem::COOKED_CHICKEN,
			ItemItem::RAW_RABBIT, ItemItem::COOKED_RABBIT,
			ItemItem::RAW_MUTTON, ItemItem::COOKED_MUTTON,
			ItemItem::ROTTEN_FLESH
		];
	}

	/**
	 * TamableMob::setTarget - a tamed pet NEVER turns on its owner:
	 * vanilla wolves hit by their owner just whine. Without the guard,
	 * HurtByTargetGoal kept the owner as the attack target forever -
	 * the permanently angry, forever attacking wolf.
	 *
	 * Vanilla Wolf::setAttackTarget also syncs the angry state: the
	 * ANGRY flag rides with having a target while untamed (bit 21,
	 * +3 on the 1.1 wire); tamed wolves defend without it.
	 */
	public function setTarget($target){
		if($target !== null and $this->isTamed() and $target instanceof Player
				and $this->getOwnerId() !== null and $target->getId() === $this->getOwnerId()){
			$target = null;
		}
		parent::setTarget($target);

		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_ANGRY,
			$target !== null and !$this->isTamed(), self::DATA_TYPE_LONG);

	}

	/**
	 * Wolf::interact - the full right-click set:
	 *  - bone on a wild wolf: 1/3 taming chance (Wolf::tame). Success
	 *    shows hearts, gives the red collar and switches to the tamed
	 *    model; failure puffs smoke, both exactly like vanilla.
	 *  - empty hand on a tamed wolf: toggle sitting (the vanilla
	 *    "sit/stay" command, SitGoal::wantToSit).
	 *  - dye on a tamed wolf: recolor the collar (dye meta maps to the
	 *    wool palette inverted: ink 0 -> black 15, bone meal 15 -> white 0).
	 *  - meat on a tamed adult: breed / grow babies.
	 */
	public function onRightClick(Player $player, \pocketmine\item\Item $item){
		if(!$this->isTamed() and $item->getId() === ItemItem::BONE){
			$this->consumeHeldItem($player);

			if(mt_rand(1, 3) === 1){
				$this->setTamed(true);
				$this->setOwnerId($player->getId());
				$this->setOwnerUUID($player->getUniqueId());
				$this->spawnTameParticles(true);
			}else{
				$this->spawnTameParticles(false);
			}
			return true;
		}

		if($this->isTamed()){
			if($item->getId() === ItemItem::AIR){
				$this->toggleSit();
				return true;
			}

			if($item->getId() === ItemItem::DYE){
				$this->setCollarColor(15 - $item->getDamage());
				$this->consumeHeldItem($player);
				return true;
			}

			if(parent::onRightClick($player, $item)){
				return true;
			}
		}

		return false;
	}

	/**
	 * Vanilla sit/stay toggle - flips SitGoal's wantToSit, which puts the
	 * wolf down (SitGoal::start) or lets it stand up and follow again.
	 */
	public function toggleSit(){
		if($this->isSitting()){
			$this->setSitting(false);
			if($this->sitGoal !== null){
				$this->sitGoal->wantToSit(false);
			}
		}else{
			$this->setSitting(true);
			if($this->sitGoal !== null){
				$this->sitGoal->wantToSit(true);
			}
		}
	}

	/**
	 * Hearts on a successful tame, gray smoke on a failed one
	 * (Wolf::tame / the Level::addParticle calls of the era).
	 *
	 * @param bool $success
	 */
	private function spawnTameParticles($success){
		$pos = new \pocketmine\math\Vector3($this->x, $this->y + $this->height * 0.5, $this->z);
		for($i = 0; $i < 7; ++$i){
			$v = new \pocketmine\math\Vector3(
				$this->x + (mt_rand(0, 1000) / 1000 - 0.5) * 0.8,
				$this->y + 0.5 + mt_rand(0, 1000) / 1000,
				$this->z + (mt_rand(0, 1000) / 1000 - 0.5) * 0.8
			);
			$this->getLevel()->addParticle($success
				? new \pocketmine\level\particle\HeartParticle($v)
				: new \pocketmine\level\particle\SmokeParticle($v));
		}
	}


	public $width = 0.6;
	public $length = 0.9;
	public $height = 0.85;

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.3;

	public $dropExp = [1, 3];
	
	public function getName() : string{
		return "Wolf";
	}
	
	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Wolf::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$pk->metadataContext = 'wolf'; //collar key 16 -> Tamable wire key 20, owner/folds per era
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}
}