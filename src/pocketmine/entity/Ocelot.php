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

use pocketmine\nbt\tag\ByteTag;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\item\Item as ItemItem;
use pocketmine\level\format\FullChunk;
use pocketmine\nbt\tag\CompoundTag;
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

class Ocelot extends Animal{
	/** @var \pocketmine\entity\goals\SitGoal|null kept for toggleSit() */
	protected $sitGoal = null;

	public function isTamed() : bool{
		return isset($this->namedtag->Tamed) and ((int) $this->namedtag["Tamed"]) === 1;
	}

	public function setTamed(bool $tamed){
		$this->namedtag->Tamed = new \pocketmine\nbt\tag\ByteTag("Tamed", $tamed ? 1 : 0);
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_TAMED, $tamed, self::DATA_TYPE_LONG);
	}

	public function isSitting() : bool{
		return isset($this->namedtag->Sitting) and ((int) $this->namedtag["Sitting"]) === 1;
	}

	public function setSitting(bool $sitting){
		$this->namedtag->Sitting = new \pocketmine\nbt\tag\ByteTag("Sitting", $sitting ? 1 : 0);
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_SITTING, $sitting, self::DATA_TYPE_LONG);
	}

	public function getOwnerId(){
		return isset($this->namedtag->Owner) ? (int) $this->namedtag["Owner"] : null;
	}

	public function setOwnerId($id){
		$this->namedtag->Owner = new \pocketmine\nbt\tag\LongTag("Owner", $id);
		$this->setDataProperty(self::DATA_OWNER_EID, self::DATA_TYPE_LONG, $id);
	}

	/**
	 * The stable owner identity (entity ids are reassigned each session).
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

	public function getOwnerUUIDString(){
		return isset($this->namedtag->OwnerUUID) ? (string) $this->namedtag["OwnerUUID"] : null;
	}

	public function getOwner(){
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

	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Ocelot ctor (Ghidra)
		$goals->addGoal(1, new FloatGoal($this));
		$goals->addGoal(2, $this->sitGoal = new SitGoal($this));
		$goals->addGoal(3, new TemptGoal($this, 1.2, [ItemItem::RAW_FISH], true));
		$goals->addGoal(4, new FollowOwnerGoal($this, 1.0, 10.0, 5.0));
		$goals->addGoal(5, new MountPathingGoal($this, 1.25, false, true));
		$goals->addGoal(6, new OcelotSitOnBlockGoal($this, 0.8));
		$goals->addGoal(7, new LeapAtTargetGoal($this, 0.3, true));
		$goals->addGoal(8, new OcelotAttackGoal($this));
		$goals->addGoal(9, new BreedGoal($this, 1.0));
		$goals->addGoal(10, new RandomStrollGoal($this, 0.8, 10, 7));
		$goals->addGoal(10, new LookAtPlayerGoal($this, 10.0, 0.02));

		$targets->addGoal(4, new NearestAttackableTargetGoal($this, Chicken::class, 16.0, 0, true, false));
	}

	const NETWORK_ID = 22;

	const DATA_CAT_TYPE = 18;

	const TYPE_WILD = 0;
	const TYPE_TUXEDO = 1;
	const TYPE_TABBY = 2;
	const TYPE_SIAMESE = 3;

	public $width = 0.6;
	public $length = 2.188;
	public $height = 0.7;

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.3;

	public $dropExp = [1, 3];
	
	public function getName() : string{
		return "Ocelot";
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		/*
		 * CatType 0 is the WILD ocelot skin; 1-3 are the tamed cat
		 * skins (Ocelot::setCatType rolls one on taming). Spawning
		 * wild ocelots with a random 1-3 made 3 of 4 spawn looking
		 * like someone's pet cat.
		 */
		if(!isset($nbt->CatType) or !$this->isTamedNbt($nbt)){
			$nbt->CatType = new ByteTag("CatType", 0);
		}
		parent::__construct($chunk, $nbt);

		$this->setDataProperty(self::DATA_CAT_TYPE, self::DATA_TYPE_BYTE, $this->getCatType());

		//saved pets come back as pets (the sit state re-arms in initAI)
		if($this->isTamed()){
			$this->setTamed(true);
			$ownerId = $this->getOwnerId();
			if($ownerId !== null){
				$this->setDataProperty(self::DATA_OWNER_EID, self::DATA_TYPE_LONG, $ownerId);
			}
		}
	}

	/**
	 * NBT-level tamed check for the constructor (before the entity is
	 * fully initialized).
	 *
	 * @param CompoundTag $nbt
	 *
	 * @return bool
	 */
	private function isTamedNbt(CompoundTag $nbt) : bool{
		return isset($nbt->Tamed) and ((int) $nbt["Tamed"]) === 1;
	}

	public function setCatType(int $type){
		$this->namedtag->CatType = new ByteTag("CatType", $type);
		$this->setDataProperty(self::DATA_CAT_TYPE, self::DATA_TYPE_BYTE, $type);
	}

	public function getBreedingFood(){
		//OcelotAnimal::isFoodItem - raw fish for both taming and breeding
		return [ItemItem::RAW_FISH];
	}

	/**
	 * Ocelot::interact - raw fish on a wild ocelot is a taming attempt
	 * (1/3, like the wolf's bone): success tames it, rolls one of the
	 * three cat skins (Ocelot::setCatType) and shows hearts. An empty
	 * hand on a tamed cat toggles sitting; fish on a tamed adult breeds.
	 */
	public function onRightClick(Player $player, \pocketmine\item\Item $item){
		if(!$this->isTamed() and $item->getId() === ItemItem::RAW_FISH){
			$this->consumeHeldItem($player);

			if(mt_rand(1, 3) === 1){
				$this->setTamed(true);
				$this->setOwnerId($player->getId());
				$this->setOwnerUUID($player->getUniqueId());
				$this->setCatType(mt_rand(self::TYPE_TUXEDO, self::TYPE_SIAMESE));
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

			if(parent::onRightClick($player, $item)){
				return true;
			}
		}

		return false;
	}

	/**
	 * Vanilla sit/stay toggle - flips SitGoal's wantToSit.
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
	 * Hearts on a successful tame, gray smoke on a failed one.
	 *
	 * @param bool $success
	 */
	private function spawnTameParticles($success){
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

	protected function initAI(){
		parent::initAI();

		//a saved sitting cat keeps sitting after the reload
		if($this->isSitting() and $this->sitGoal !== null){
			$this->sitGoal->wantToSit(true);
		}
	}

	public function getCatType() : int{
		return (int) $this->namedtag["CatType"];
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
		$pk->metadataContext = 'ocelot'; //TamableAnimal: owner key 17 on 0.14/0.15, key 18 = cat skin
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}
}