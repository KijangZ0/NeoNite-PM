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

use pocketmine\block\Wool;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\network\protocol\AddEntityPacket;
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

class Sheep extends Animal implements Colorable{
	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Sheep ctor (Ghidra)
		$goals->addGoal(0, new FloatGoal($this));
		$goals->addGoal(1, new PanicGoal($this, 1.25));
		$goals->addGoal(2, new MountPathingGoal($this, 1.25, false, true));
		$goals->addGoal(3, new BreedGoal($this, 1.0));
		$goals->addGoal(4, new TemptGoal($this, 1.2, [ItemItem::WHEAT], false));
		$goals->addGoal(5, new FollowParentGoal($this, 1.1));
		$goals->addGoal(6, new EatBlockGoal($this));
		$goals->addGoal(7, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(8, new LookAtPlayerGoal($this, 6.0, 0.02));
		$goals->addGoal(8, new RandomLookAroundGoal($this));
	}

	const NETWORK_ID = 13;

	const DATA_COLOR_INFO = 16;

	public $width = 0.9;
	public $length = 1.4375;
	public $height = 1.3;

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.23;
	
	public function getName() : string{
		return "Sheep";
	}

	public function __construct(FullChunk $chunk, CompoundTag $nbt){
		if(!isset($nbt->Color)){
			$nbt->Color = new ByteTag("Color", self::getRandomColor());
		}
		if(!isset($nbt->Sheared)){
			$nbt->Sheared = new ByteTag("Sheared", 0);
		}
		parent::__construct($chunk, $nbt);

		$this->setDataProperty(self::DATA_COLOR_INFO, self::DATA_TYPE_BYTE, $this->getColor());

		/*
		 * The sheared state rides in the DATA_FLAGS long (bit 26 on
		 * 0.14/0.15/0.16/1.0, 29 on 1.1 after the flag shift) - writeMetadata16
		 * forwards it now that the state-bit mask is not cut at bit 5.
		 */
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_SHEARED, $this->isSheared(), self::DATA_TYPE_LONG);
	}

	public function getBreedingFood(){
		return [ItemItem::WHEAT];
	}

	public function isSheared() : bool{
		return isset($this->namedtag->Sheared) and ((int) $this->namedtag["Sheared"]) === 1;
	}

	public function setSheared(bool $sheared){
		$this->namedtag->Sheared = new ByteTag("Sheared", $sheared ? 1 : 0);
		$this->setDataFlag(self::DATA_FLAGS, self::DATA_FLAG_SHEARED, $sheared, self::DATA_TYPE_LONG);
		/*
		 * 0.14/0.15 clients read the sheared state from bit 4 of the
		 * COLOUR key (Sheep::isSheared reads getInt8(0x10) >> 4), and
		 * the legacy writer folds the flag into the colour byte - it
		 * needs both keys in the same update, so re-send the pair.
		 */
		if(isset($this->dataProperties[self::DATA_COLOR_INFO])){
			$this->sendData($this->hasSpawned, [
				self::DATA_FLAGS => $this->dataProperties[self::DATA_FLAGS],
				self::DATA_COLOR_INFO => $this->dataProperties[self::DATA_COLOR_INFO],
			]);
		}
	}

	/**
	 * Sheep::eatGrassBonus (mob vtable +0x288) - eating grass regrows
	 * the wool in the sheep's own color (EatBlockGoal calls this).
	 */
	public function eatGrassBonus(){
		if($this->isSheared()){
			$this->setSheared(false);
		}
	}

	/**
	 * Sheep::interact with shears: drop 1-3 wool of the sheep's color
	 * and mark it sheared - the client renders the wool-less sheep from
	 * the DATA_FLAG_SHEARED bit while 0.14/0.15 viewers at least get the
	 * state on their (identically numbered) flag bit.
	 */
	public function onRightClick(Player $player, \pocketmine\item\Item $item){
		if($item->getId() === ItemItem::SHEARS and !$this->isSheared() and $this->getAge() >= 0){
			$this->setSheared(true);

			$count = mt_rand(1, 3);
			for($i = 0; $i < $count; ++$i){
				$this->getLevel()->dropItem($this, ItemItem::get(ItemItem::WOOL, $this->getColor(), 1));
			}

			//shears lose one durability like a tool use (creative: free)
			if(!$player->isCreative()){
				$item->useOn($this);
				if($item->getDamage() >= $item->getMaxDurability()){
					$player->getInventory()->setItemInHand(ItemItem::get(ItemItem::AIR, 0, 1));
				}else{
					$player->getInventory()->setItemInHand($item);
				}
			}
			return true;
		}

		return parent::onRightClick($player, $item);
	}

	public static function getRandomColor() : int{
		$rand = "";
		$rand .= str_repeat(Wool::WHITE . " ", 20);
		$rand .= str_repeat(Wool::ORANGE . " ", 5);
		$rand .= str_repeat(Wool::MAGENTA . " ", 5);
		$rand .= str_repeat(Wool::LIGHT_BLUE . " ", 5);
		$rand .= str_repeat(Wool::YELLOW . " ", 5);
		$rand .= str_repeat(Wool::GRAY . " ", 10);
		$rand .= str_repeat(Wool::LIGHT_GRAY . " ", 10);
		$rand .= str_repeat(Wool::CYAN . " ", 5);
		$rand .= str_repeat(Wool::PURPLE . " ", 5);
		$rand .= str_repeat(Wool::BLUE . " ", 5);
		$rand .= str_repeat(Wool::BROWN . " ", 5);
		$rand .= str_repeat(Wool::GREEN . " ", 5);
		$rand .= str_repeat(Wool::RED . " ", 5);
		$rand .= str_repeat(Wool::BLACK . " ", 10);
		$arr = explode(" ", $rand);
		return intval($arr[mt_rand(0, count($arr) - 1)]);
	}

	public function getColor() : int{
		return (int) $this->namedtag["Color"];
	}

	public function setColor(int $color){
		$this->namedtag->Color = new ByteTag("Color", $color);
	}
	
	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Sheep::NETWORK_ID;
		$pk->x = $this->x;
		$pk->y = $this->y;
		$pk->z = $this->z;
		$pk->speedX = $this->motionX;
		$pk->speedY = $this->motionY;
		$pk->speedZ = $this->motionZ;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->metadata = $this->dataProperties;
		$pk->metadataContext = 'sheep'; //key 16 = colour, remapped on 1.0+
		$player->dataPacket($pk);

		parent::spawnTo($player);
	}

	public function getDrops(){
		$drops = [];
		if(!$this->isSheared()){
			$drops[] = ItemItem::get(ItemItem::WOOL, $this->getColor(), 1);
		}
		return $drops;
	}
}