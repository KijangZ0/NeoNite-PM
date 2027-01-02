<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____  
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \ 
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/ 
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_| 
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 * 
 *
*/

namespace pocketmine\entity;


use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\item\Item as ItemItem;
use pocketmine\item\enchantment\Enchantment;
use pocketmine\network\Network;
use pocketmine\network\protocol\AddEntityPacket;
use pocketmine\Player;
use pocketmine\math\Vector3;
use pocketmine\event\entity\EntityDamageEvent;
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

class Zombie extends Monster{
	/** Mob +0x1ad: adult zombies / normal skeletons burn in daylight */
	public $sunburns = true;
	protected function registerGoals(\pocketmine\entity\goals\GoalSelector $goals, \pocketmine\entity\goals\GoalSelector $targets){
		// Zombie ctor addr 0x00541650
		$goals->addGoal(0, new FloatGoal($this));
		$goals->addGoal(1, new BreakDoorGoal($this));
		$goals->addGoal(2, new MountPathingGoal($this, 1.25, false, true));
		$goals->addGoal(3, new MeleeAttackGoal($this, 1.0, false, Player::class));
		$goals->addGoal(4, new MoveTowardsRestrictionGoal($this, 1.0));
		$goals->addGoal(6, new RandomStrollGoal($this, 1.0, 10, 7));
		$goals->addGoal(7, new LookAtPlayerGoal($this, 8.0, 0.02));
		$goals->addGoal(7, new RandomLookAroundGoal($this));

		// Zombie::postInit addr 0x0052e490
		$targets->addGoal(1, new HurtByTargetGoal($this, false));
		$targets->addGoal(2, new NearestAttackableTargetGoal($this, Player::class, 16.0, 0, true, false));
		$targets->addGoal(2, new NearestAttackableTargetGoal($this, Villager::class, 16.0, 0, true, false));
	}

	const NETWORK_ID = 32;

	public $width = 0.6;
	public $length = 0.6;
	public $height = 1.95;

	/*
	 * Humanoid rig: every player-model mob (Zombie and its ZombieVillager
	 * / Husk children) returns the fixed 1.62 in the 0.14-0.15 client
	 * engine (Entity::getEyeHeight override, same constant as the player
	 * - the rig IS the player model), not height * 0.85. Sending
	 * 1.95 * 0.85 = 1.6575 floats the client's copy 0.0375 above the
	 * ground; those clients run their own gravity on remote entities,
	 * so every per-tick MoveEntity pops it back up mid-fall - the mob
	 * visibly vibrates in y and its client-side fall distance grows
	 * without bound while it walks (the fall-damage flash on every
	 * pause). With the exact eye height the client's feet land on the
	 * block surface and nothing fights.
	 */
	public function getVanillaEyeHeight(){
		return 1.62;
	}

	/** Vanilla MOVEMENT_SPEED attribute (Java registerAttributes) */
	protected $movementSpeed = 0.23;

	public $dropExp = [5, 5];

	/*
	 * The legacy build carried drag = 0.2 / gravity = 0.3 overrides
	 * here, which crushed the 0.42 auto-step jump to a 0.5 block hop -
	 * zombies could never clear a 1-block step and bounced at its face
	 * forever. Vanilla Mob gravity is 0.08 with 0.02 drag (Living).
	 */

	private $moveDirection = null; //移动方向
	private $moveSpeed = 0.2; //移动速度
	private $hated = false; //仇恨的玩家
	private $tempTicker = 0;
	private $tempTicking = false; //走出困境计时器
	private $moveTicker = 0; //运动计时器
	private $hate_r = 16; //仇恨半径
	private $attack_r = 1.5; //攻击半径
	private $fire_r = 1.3; //点燃半径
	private $hateTicker = 0; //仇恨计时器

	public function getName() : string{
		return "Zombie";
	}
	
	public function initEntity(){
		$this->setMaxHealth(20);
		parent::initEntity();
	}
	
	public function attack($damage, EntityDamageEvent $source){
		parent::attack($damage, $source);
		
		if($source instanceof EntityDamageByEntityEvent){
			$e = $source->getDamager();
			
			$deltaX = $this->x - $e->x;
			$deltaZ = $this->z - $e->z;
			$this->knockBack($e, $damage, $deltaX / 100, $deltaZ / 100, $source->getKnockBack());
		}
	}

	
	private function generateRandomDirection(){
		return new Vector3(mt_rand(-1000, 1000) / 1000, 0, mt_rand(-1000, 1000) / 1000);
	}
	
	/*
	 * 返回一个一位小数
	*/
	private function toFloat($num){
		while(((abs($num) > 1) or (abs($num) < 0.1)) and (abs($num) > 0)) {
			if(abs($num) > 1) $num /= 10;
			if(abs($num) < 0.1) $num *= 10;
		}
		return $num;
	}
	
	private function generateDirection(Vector3 $pos){
		return new Vector3($this->toFloat($pos->x - $this->x), 0, $this->toFloat($pos->z - $this->z));
	}
	
	private function getNearestPlayer(){
		$dis = PHP_INT_MAX;
		$player = false;
		foreach($this->getViewers() as $p){
			if($p->distance($this) < $dis){
				$dis = $p->distance($this);
				$player = $p;
			}
		}
		return (($dis <= $this->hate_r) ? $p : false);
	}
	
	private function getVelY(){
		$expectedPos = (new Vector3($this->x + $this->moveDirection->x * $this->moveSpeed, $this->y + $this->motionY, $this->z + $this->moveDirection->z * $this->moveSpeed))->round();
		$block0 = $this->getLevel()->getBlock($expectedPos);
		$block1 = $this->getLevel()->getBlock($expectedPos->add(0, 1, 0));
		if($block1->getId() != 0) return 1.2;
		return 0;
	}
	
	public function onUpdate($currentTick){
		if($this->closed !== false){
			return false;
		}
		
		return parent::onUpdate($currentTick);
		
		$this->lastUpdate = $currentTick;

		$this->timings->startTiming();

		$hasUpdate = parent::onUpdate($currentTick);

		if($this->isAlive()){
			/* Don't use time directly
			 * Instead, get remainder of current time divided by 24,000
			 * This tells us the time of day, which is what we really need
			 */
			$timeOfDay = abs($this->getLevel()->getTime() % 24000);
			if(0 < $timeOfDay and $timeOfDay < 13000) $this->setOnFire(2); //僵尸起火
			
			$p = $this->getNearestPlayer();//找到最近的可以被仇恨的玩家
			if(!$p) {
				$this->hated = false;
				if(++$this->moveTicker >= 100) {
					$this->moveDirection = $this->generateRandomDirection();
					$this->moveTicker = 0;
				}
			}else{
				$this->hated = $p;
				if($p->distance($this) <= $this->fire_r) $p->setOnFire(2); //点燃玩家
				if(!$this->tempTicking){
					if(++$this->hateTicker >= 10 or $this->moveDirection == null) { //每0.5秒获取僵尸前进的新方向
						$this->moveDirection = $this->generateDirection($p);
						$this->hateTicker = 0;
					}
				}
			}
			
			
			if($this->tempTicking) { //帮助僵尸寻找新的方向走出困境
				if(++$this->tempTicker >= 20) {
					$this->tempTicking = false;
					$this->tempTicker = 0;
				}
			}
			
			if($this->hated instanceof Player){ //攻击玩家
				if($this->hated->distance($this) < $this->attack_r) $this->hated->attack(2, new EntityDamageByEntityEvent($this, $this->hated, EntityDamageEvent::CAUSE_ENTITY_ATTACK, 2));
			}
			
			if($this->moveDirection != null){
				if($this->motionX ** 2 + $this->motionZ ** 2 <= $this->moveDirection->lengthSquared()){
					$motionY = $this->getVelY(); //僵尸运动计算
					if($motionY >= 0){
						$this->motionX = $this->moveDirection->x * $this->moveSpeed;
						$this->motionZ = $this->moveDirection->z * $this->moveSpeed;
						$this->motionY = $motionY;
					}else{
						$this->moveDirection = $this->generateRandomDirection(); //生成随机运动方向
						$this->moveTicker = 0;
						$this->tempTicking = true;
					}
				}
			}else{
				$this->moveDirection = $this->generateRandomDirection();
				$this->moveTicker = 0;
			}
			
			//var_dump($this->moveDirection,$this->motionX,$this->motionZ);
			
			$expectedPos = new Vector3($this->x + $this->motionX, $this->y + $this->motionY, $this->z + $this->motionZ);
			
			if($this->motionY == 0) $this->motionY -= $this->gravity; //重力计算

			$this->move($this->motionX, $this->motionY, $this->motionZ);

			if($expectedPos->distanceSquared($this) > 0){
				$this->moveDirection = $this->generateRandomDirection();
			}
			
			$friction = 1 - $this->drag;

			$this->motionX *= $friction;
			//$this->motionY *= 1 - $this->drag;
			$this->motionZ *= $friction;

			$f = sqrt(($this->motionX ** 2) + ($this->motionZ ** 2));
			$this->yaw = (-atan2($this->motionX, $this->motionZ) * 180 / M_PI); //视角计算
			//$this->pitch = (-atan2($f, $this->motionY) * 180 / M_PI);
			
			$this->updateMovement();
		}
		
		$this->timings->stopTiming();

		return $hasUpdate or !$this->onGround or abs($this->motionX) > 0.00001 or abs($this->motionY) > 0.00001 or abs($this->motionZ) > 0.00001;
	}

	public function spawnTo(Player $player){
		$pk = new AddEntityPacket();
		$pk->eid = $this->getId();
		$pk->type = Zombie::NETWORK_ID;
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
	}

	public function getDrops(){
		$lootingL = 0;
		$cause = $this->lastDamageCause;
		$drops = [];
		if($cause instanceof EntityDamageByEntityEvent and $cause->getDamager() instanceof Player){
			$lootingL = $cause->getDamager()->getItemInHand()->getEnchantmentLevel(Enchantment::TYPE_WEAPON_LOOTING);
			if(mt_rand(0, 199) < (5 + 2 * $lootingL)){
				switch(mt_rand(0, 3)){
					case 0:
						$drops[] = ItemItem::get(ItemItem::IRON_INGOT, 0, 1);
						break;
					case 1:
						$drops[] = ItemItem::get(ItemItem::CARROT, 0, 1);
						break;
					case 2:
						$drops[] = ItemItem::get(ItemItem::POTATO, 0, 1);
						break;
				}
			}
			$count = mt_rand(0, 2 + $lootingL);
			if($count > 0){
				$drops[] = ItemItem::get(ItemItem::ROTTEN_FLESH, 0, $count);
			}
		}

		return $drops;
	}
}
